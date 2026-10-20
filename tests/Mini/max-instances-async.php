<?php
/**
 * Tests: addService() maxInstances with an async runtime (phasync).
 * Skipped unless phasync is installed. Run with the autoloader of a project that has
 * both fubber/mini and phasync/phasync, e.g.: MINI_TEST_AUTOLOAD=/path/vendor/autoload.php php this-file
 */

if (($autoload = getenv('MINI_TEST_AUTOLOAD')) && is_file($autoload)) {
    require $autoload;
}
require __DIR__ . '/../../ensure-autoloader.php';
require_once __DIR__ . '/../assert.php';

if (!class_exists(\phasync::class)) {
    echo "- skipped (phasync not installed)\n";
    return;
}

use mini\Mini;
use mini\Lifetime;
use mini\Async\AsyncInterface;
use mini\Exceptions\ServiceUnavailableException;

$mini = Mini::$mini;

$mini->set(AsyncInterface::class, new class implements AsyncInterface {
    public function run(Closure $fn, array $args = [], ?object $context = null): mixed { return \phasync::run($fn, $args); }
    public function go(Closure $coroutine, array $args = [], ?object $context = null): Fiber { return \phasync::go($coroutine, $args); }
    public function await(Fiber $fiber): mixed { return \phasync::await($fiber); }
    public function sleep(float $seconds = 0): void { \phasync::sleep($seconds); }
    public function awaitStream($resource, int $mode): mixed { throw new LogicException('unused'); }
    public function defer(Closure $callback): void { \phasync::defer($callback); }
    public function handleException(\Throwable $exception, ?Closure $source = null): void { throw $exception; }
});

// Each fiber is one scope; the scope object is dropped when the task ends (like a request ending),
// since the Fiber object itself stays referenced by the awaiting code.
$scopes = new WeakMap();
$mini->setScopeResolver(function () use ($scopes) { return $scopes[Fiber::getCurrent()] ??= new stdClass(); });

$live = 0; $peak = 0;
$mini->addService('test.pooled', Lifetime::Scoped, function () use (&$live, &$peak) {
    $o = new class($live) { function __construct(private int &$live) { $this->live++; } function __destruct() { $this->live--; } };
    $peak = max($peak, $live);
    return $o;
}, 20);
$slive = 0; $speak = 0;
$mini->addService('test.suspending', Lifetime::Scoped, function () use (&$slive, &$speak) {
    \phasync::sleep(0.01);   // like new PDO() connecting cooperatively: other scopes run meanwhile
    $o = new class($slive) { function __construct(private int &$live) { $this->live++; } function __destruct() { $this->live--; } };
    $speak = max($speak, $slive);
    return $o;
}, 5);
$mini->addService('test.tight', Lifetime::Scoped, fn() => new stdClass(), 1, 0.1);
\mini\bootstrap();

$done = 0;
\phasync::run(function () use ($mini, &$done, $scopes) {
    $fibers = [];
    for ($i = 0; $i < 25; $i++) {
        $fibers[] = \phasync::go(function () use ($mini, &$done, $scopes) {
            $mini->get('test.pooled');
            \phasync::sleep(0.05);
            $done++;
            unset($scopes[Fiber::getCurrent()]);
        });
    }
    foreach ($fibers as $f) \phasync::await($f);
});
assert_eq(25, $done);
assert_true($peak <= 20, "peak was $peak");
echo "✓ 25 scopes complete with max 20 live (peak $peak)\n";

$sdone = 0;
\phasync::run(function () use ($mini, &$sdone, $scopes) {
    $fibers = [];
    for ($i = 0; $i < 12; $i++) {
        $fibers[] = \phasync::go(function () use ($mini, &$sdone, $scopes) {
            $mini->get('test.suspending');
            \phasync::sleep(0.02);
            $sdone++;
            unset($scopes[Fiber::getCurrent()]);
        });
    }
    foreach ($fibers as $f) \phasync::await($f);
});
assert_eq(12, $sdone);
assert_true($speak <= 5, "peak with suspending factory was $speak");
echo "✓ a suspending factory never overshoots the limit (peak $speak of 5)\n";

$caught = null;
\phasync::run(function () use ($mini, &$caught) {
    $holder = \phasync::go(function () use ($mini) { $mini->get('test.tight'); \phasync::sleep(0.5); });
    \phasync::sleep(0.01);
    $waiter = \phasync::go(function () use ($mini, &$caught) {
        try { $mini->get('test.tight'); } catch (ServiceUnavailableException $e) { $caught = $e; }
    });
    \phasync::await($waiter);
    \phasync::await($holder);
});
assert_true($caught instanceof ServiceUnavailableException);
assert_contains('test.tight', $caught->getMessage());
echo "✓ timeout throws ServiceUnavailableException\n";
