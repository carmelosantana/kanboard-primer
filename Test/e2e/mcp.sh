#!/usr/bin/env bash
# Primer's MCP tools over HTTP on a throwaway Kanboard, with the notes panel in a browser.
# Usage: PLAYWRIGHT=<playwright package> bash Test/e2e/mcp.sh /path/to/McpServer
# KB_IMAGE, MCP_TEST_PORT and MCP_TEST_SUBNET (for when Docker's address pools are full) are optional.
set -euo pipefail
cd "$(dirname "$0")/../.."
mcp=$(cd "${1:?Pass a McpServer 0.7.0 checkout}" && pwd)
name=kb-mcp-primer-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker volume rm "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT
free_port() {
    for port in $(seq 18200 18299); do
        (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null || { echo "$port"; return; }
    done
    echo 'No free port in 18200-18299' >&2
    return 1
}
port=${MCP_TEST_PORT:-$(free_port)}
network=()
if [[ -n "${MCP_TEST_SUBNET:-}" ]]; then
    docker network create --subnet "$MCP_TEST_SUBNET" "$name" >/dev/null
    network=(--network "$name")
fi
cat >"$work/entry.sh" <<'ENTRY'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
ENTRY
chmod -R a+rX "$work"
docker run --pull=never -d --name "$name" "${network[@]}" -p "127.0.0.1:$port:80" -e LOG_DRIVER=stderr \
    -v "$name:/var/www/app/data" --tmpfs /var/www/app/plugins:mode=0777 \
    -v "$mcp:/var/www/app/plugins/McpServer:ro" -v "$PWD:/var/www/app/plugins/Primer:ro" -v "$work/entry.sh:/tmp/entry.sh:ro" \
    --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
for i in {1..60}; do
    if curl -fs "http://127.0.0.1:$port/mcp/health" | grep '"status":"ok"'; then break; fi
    if [[ $i == 60 ]]; then docker logs "$name" 2>&1 | tail -20 >&2; exit 1; fi
    sleep 1
done

umask 077
docker exec -i -e PORT="$port" -u nginx "$name" php >"$work/seed.json" <<'PHP'
<?php
require '/var/www/app/app/common.php';
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

$container['configModel']->save(['application_url' => 'http://127.0.0.1:'.getenv('PORT').'/', 'mcpserver_limit_user_per_min' => 5000]);
$project = $container['projectModel']->create(['name' => 'Ops']);
$other = $container['projectModel']->create(['name' => 'Hidden']);
$tokens = new TokenStore($container['db']);
$issued = [];
foreach (['member' => [$project, Role::PROJECT_MEMBER], 'viewer' => [$project, Role::PROJECT_VIEWER], 'outsider' => [$other, Role::PROJECT_MANAGER]] as $user => [$in, $role]) {
    $users[$user] = $container['userModel']->create(['username' => $user, 'password' => 'fixture-'.$user]);
    $container['projectUserRoleModel']->addUser($in, $users[$user], $role);
    $issued[$user] = $user.':'.$tokens->issue($users[$user], 'e2e', 'write', null)['token'];
    $issued[$user.'Read'] = $user.':'.$tokens->issue($users[$user], 'e2e read', 'read', null)['token'];
}
$docs = $container['primerDocModel'];
$fields = ['description' => 'How we work', 'replaces_id' => null];
$rules = $docs->create($project, ['title' => 'House rules', 'tier' => 'always', 'body' => 'Write tests first.'] + $fields, $users['member']);
$docs->save($rules, 'Write tests first. Then ship.', ['title' => 'House rules', 'tier' => 'always'] + $fields, $users['member'], 1);
$long = $docs->create($project, ['title' => 'Long brief', 'tier' => 'optional', 'body' => str_repeat('é😀 brief ', 20000)] + $fields, $users['member']);
$foreign = $docs->create($other, ['title' => 'Hidden brief', 'tier' => 'always', 'body' => 'Not for you.'] + $fields, $users['outsider']);
$task = $container['taskCreationModel']->create(['title' => 'Fix the worker', 'project_id' => $project]);
$hidden = $container['taskCreationModel']->create(['title' => 'Hidden task', 'project_id' => $other]);
echo json_encode(compact('project', 'other', 'rules', 'long', 'foreign', 'task', 'hidden') + ['tokens' => $issued], JSON_THROW_ON_ERROR);
PHP
BOARD="http://127.0.0.1:$port/" node Test/e2e/mcp.mjs "$work/seed.json"
if docker logs "$name" 2>&1 | grep -E 'refused provider|PHP (Warning|Fatal|Deprecated)|failed with|-byte input schema'; then
    echo 'Unexpected lines in the server log' >&2
    exit 1
fi
echo 'PASS nothing refused and no PHP errors in the server log'
