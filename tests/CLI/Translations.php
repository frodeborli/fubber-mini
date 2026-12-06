<?php
/**
 * Tests for bin/mini-translations.php: which strings the scanner finds.
 *
 * Runs the CLI on a throwaway project and reads its JSON listing (source file => strings).
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Test;

$test = new class extends Test {
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mini-translations-cli-test-' . getmypid();
        @mkdir($this->dir . '/src', 0777, true);
        @mkdir($this->dir . '/_cache/templates/_views', 0777, true);
    }

    /** @return array<string, list<string>> */
    private function scan(): array
    {
        $cmd = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/mini-translations.php', '--format=json'];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($proc);
        $data = json_decode($out, true);
        $this->assertTrue(is_array($data), "CLI output is not JSON: $out $err");

        return array_map(fn ($strings) => array_values($strings), $data);
    }

    public function testFindsTCallsByEveryName(): void
    {
        // Regression: only an imported t( was found; \mini\t( and mini\t( were skipped, and
        // methods named t (->t(, ::t() were taken for the function.
        file_put_contents($this->dir . '/src/calls.php', <<<'PHP'
            <?php
            use function mini\t;
            echo t('Imported');
            echo \mini\t('Fully qualified');
            echo mini\t('Qualified');
            echo $object->t('A method');
            echo Foo::t('A static method');
            PHP);

        $this->assertSame(['Imported', 'Fully qualified', 'Qualified'], $this->scan()['src/calls.php']);
    }

    public function testFindsMetadataAttributeStrings(): void
    {
        // Regression: AttributeMetadataFactory translates these at runtime (source file = the
        // class file), but the scanner only knew t(), so add-missing/add-language skipped
        // them and the status check called the class's translation file orphaned.
        file_put_contents($this->dir . '/src/Entity.php', <<<'PHP'
            <?php
            use mini\Metadata\Attributes as Meta;
            use mini\Metadata\Attributes\{Title, Description, Property};

            #[Title('Events'), Description('Evenings')]
            #[Property(name: 'code', title: 'Join code', description: 'What guests type', readOnly: true)]
            class Entity
            {
                #[Meta\Title('Name'), Meta\Description(description: 'Shown to guests')]
                public string $name = 'not a title';

                #[\mini\Metadata\Attributes\Title('Starts'), SomethingElse('not translatable')]
                public ?string $starts = null;
            }
            PHP);

        $this->assertSame(
            ['Events', 'Evenings', 'Join code', 'What guests type', 'Name', 'Shown to guests', 'Starts'],
            $this->scan()['src/Entity.php']
        );
    }

    public function testSkipsCompiledTemplates(): void
    {
        // Regression: compiled templates under _cache/ were scanned like source files, which
        // made translation files for _cache/templates/... next to the templates' own.
        file_put_contents($this->dir . '/_cache/templates/_views/page.php', "<?php use function mini\\t; echo t('Compiled');");

        $this->assertFalse(array_key_exists('_cache/templates/_views/page.php', $this->scan()));
    }
};

exit($test->run());
