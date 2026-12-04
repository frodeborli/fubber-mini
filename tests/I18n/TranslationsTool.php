<?php
/**
 * Tests for bin/mini-translations.php (the `mini translations` tool), run as
 * a process against a throwaway project.
 *
 * Regressions (Dec 2026):
 *  - namespaced calls (mini\t(), \mini\t()) were not found, since PHP 8
 *    tokenizes them as one name token;
 *  - t($row['type']) registered 'type': the first quoted text in the call;
 *  - add-language left out default files with no literal t() call, and
 *    remove-orphans deleted them although their source file exists.
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Test;

$test = new class extends Test {

    private string $dir;

    /** A fresh project for each test (the runner calls setUp() once only). */
    private function fresh(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
        $this->dir = sys_get_temp_dir() . '/mini-translations-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
        @mkdir($this->dir . '/src', 0777, true);
        @mkdir($this->dir . '/_translations/default/src', 0777, true);
        file_put_contents($this->dir . '/src/a.php', <<<'PHP'
<?php
echo \mini\t('Fully qualified');
echo mini\t('Qualified');
echo t('Plain');
echo t($row['type']);
echo t($title ?? 'Fallback');
echo $object->t('Method');
echo Foo::t('Static');
echo t('Split over ' . "two lines");
echo t('Not ' . $a . 'a key');
function t($x) { return $x; }
PHP);
        // A source file translated only at runtime (no literal t() call).
        file_put_contents($this->dir . '/src/runtime.php', "<?php\n#[Description('Runtime text')]\nclass Runtime {}\n");
        file_put_contents($this->dir . '/_translations/default/src/runtime.php.json', json_encode(['Runtime text' => 'Runtime text']));
        // A translation file whose source file is gone.
        file_put_contents($this->dir . '/_translations/default/src/gone.php.json', json_encode(['Old' => 'Old']));
    }

    public function __destruct()
    {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private function tool(string ...$args): string
    {
        $cmd = 'cd ' . escapeshellarg($this->dir) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(__DIR__ . '/../../bin/mini-translations.php') . ' '
            . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        return (string) shell_exec($cmd);
    }

    private function json(string $rel): array
    {
        return json_decode((string) file_get_contents($this->dir . '/_translations/' . $rel), true) ?? [];
    }

    public function testFindsNamespacedCallsAndOnlyLiteralKeys(): void
    {
        $this->fresh();
        $this->tool('add-missing');
        $keys = array_keys($this->json('default/src/a.php.json'));
        sort($keys);
        $this->assertSame(['Fully qualified', 'Plain', 'Qualified', 'Split over two lines'], $keys);
    }

    public function testAddLanguageCoversRuntimeOnlyFiles(): void
    {
        $this->fresh();
        $this->tool('add-missing');
        $this->tool('add-language', 'nb');
        $this->assertSame(['Runtime text' => null], $this->json('nb/src/runtime.php.json'));
        $this->assertTrue(array_key_exists('Qualified', $this->json('nb/src/a.php.json')));
    }

    public function testRemoveOrphansKeepsFilesWhoseSourceExists(): void
    {
        $this->fresh();
        $this->tool('remove-orphans');
        $this->assertTrue(is_file($this->dir . '/_translations/default/src/runtime.php.json'));
        $this->assertFalse(is_file($this->dir . '/_translations/default/src/gone.php.json'));
    }
};

exit($test->run());
