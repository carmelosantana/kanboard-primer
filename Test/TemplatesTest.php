<?php

use KanboardTests\units\Base;

final class TemplatesTest extends Base
{
    public function testPrimerTemplatesUseExternalScriptsAndEventListeners(): void
    {
        $root = __DIR__.'/../Template';
        foreach (['project/menu_item.php', 'context/index.php', 'context/edit.php'] as $name) {
            $this->assertFileExists($root.'/'.$name);
        }
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($templates as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $markup = file_get_contents($file->getPathname());
            $markup = preg_replace('~<script type="module" src="[^"\r\n]*">\s*</script>~i', '', $markup);
            $this->assertDoesNotMatchRegularExpression('/<script\b/i', $markup, $file->getFilename());
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $markup, $file->getFilename());
        }
    }
}
