<?php
/**
 * Translations of code under an aliased path (a package, the framework itself)
 *
 * The invariant: a t() call in an aliased package's file is translated from
 * {translations}/{lang}/{ALIAS}/{path within the package}.json, wherever the package is
 * installed in the application; Mini's own strings come from its translations/ layer.
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\I18n\Translatable;
use mini\I18n\Translator;
use mini\Mini;
use mini\Test;
use mini\Util\PathsRegistry;

$test = new class extends Test {
    private string $dir;
    private string $originalLocale;

    protected function setUp(): void
    {
        \mini\bootstrap();
        $this->originalLocale = \Locale::getDefault();
        $this->dir = sys_get_temp_dir() . '/mini-framework-translations-test-' . getmypid();
        @mkdir($this->dir . '/nb/PKG/src', 0777, true);
        file_put_contents($this->dir . '/nb/PKG/src/Thing.php.json', json_encode(['Hello' => 'Hei']));
    }

    public function testAnAliasedFileIsLookedUpByItsPathWithinTheAliasedDirectory(): void
    {
        // Regression: the file was looked up as {ALIAS}/{path from the project root}
        // (nb/PKG/vendor/acme/pkg/src/Thing.php.json, with the alias prefixed twice even),
        // so a package's translations were found only when the package was the project.
        $translator = new Translator(new PathsRegistry($this->dir), autoCreateDefaults: false);
        $translator->addPathAlias(Mini::$mini->root . '/vendor/acme/pkg', 'PKG');
        \Locale::setDefault('nb_NO');

        $translated = $translator->translate(new Translatable('Hello', [], 'vendor/acme/pkg/src/Thing.php'));
        \Locale::setDefault($this->originalLocale);
        $this->assertSame('Hei', $translated);
    }

    public function testValidatorMessagesAreTranslated(): void
    {
        // The framework layer (translations/nb/MINI/src/Validator/Validator.php.json) through
        // the default translator and its MINI alias.
        \Locale::setDefault('nb_NO');
        $message = (string) \mini\validator()->required()->isInvalid(null)->getMessage();
        \Locale::setDefault($this->originalLocale);

        $this->assertSame('Dette feltet må fylles ut.', $message);
    }
};

exit($test->run());
