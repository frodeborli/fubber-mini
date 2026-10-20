<?php
/**
 * Tests: addService() maxInstances without an async runtime
 */

require __DIR__ . '/../../ensure-autoloader.php';
require_once __DIR__ . '/../assert.php';

use mini\Mini;
use mini\Lifetime;

$mini = Mini::$mini;
$mini->addService('test.limited', Lifetime::Transient, fn() => new stdClass(), 2);
assert_throws(fn() => $mini->addService('test.badsingleton', Lifetime::Singleton, fn() => new stdClass(), 2), LogicException::class);
echo "✓ maxInstances rejected for Singleton\n";
\mini\bootstrap();

$a = $mini->get('test.limited');
$b = $mini->get('test.limited');
assert_throws(fn() => $mini->get('test.limited'), \mini\Exceptions\ServiceUnavailableException::class);
echo "✓ third live instance throws without async runtime\n";
unset($a);
$c = $mini->get('test.limited');
assert_true($c instanceof stdClass);
echo "✓ freed instance makes room again\n";
