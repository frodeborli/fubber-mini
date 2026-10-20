<?php
/**
 * Tests: Mini::setScopeResolver(), getScope(), getRequestScope() alias
 */

require __DIR__ . '/../../ensure-autoloader.php';
require_once __DIR__ . '/../assert.php';

use mini\Mini;
use mini\Lifetime;

$mini = Mini::$mini;
$current = new stdClass();
$mini->setScopeResolver(function () use (&$current) { return $current; });
$mini->addService('test.resolver.scoped', Lifetime::Scoped, fn() => new stdClass());
\mini\bootstrap();

assert_true($current === $mini->getScope());
assert_true($current === $mini->getRequestScope());
echo "✓ custom resolver used by getScope() and deprecated alias\n";

$a = $mini->get('test.resolver.scoped');
assert_true($a === $mini->get('test.resolver.scoped'));
$current = new stdClass();
assert_true($a !== $mini->get('test.resolver.scoped'));
echo "✓ Scoped services follow the custom resolver\n";

assert_throws(fn() => $mini->setScopeResolver(fn() => new stdClass()), LogicException::class);
echo "✓ setScopeResolver() throws outside Bootstrap phase\n";
