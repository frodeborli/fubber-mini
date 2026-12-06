<?php
/**
 * RequestDispatcher: the request pipeline as a PSR-15 request handler
 *
 * The invariants: handle() runs a request through the middleware and the final handler and
 * returns the response; request() and the $_GET proxy see the request of the scope they are
 * called from, also while another scope handles another request; nothing of a request is
 * visible once handle() returned; exceptions are converted, or thrown to the caller.
 */

require __DIR__ . '/../../ensure-autoloader.php';

use mini\Dispatcher\HttpDispatcher;
use mini\Dispatcher\RequestDispatcher;
use mini\Http\Message\Response;
use mini\Http\Message\ServerRequest;
use mini\Mini;
use mini\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

$test = new class extends Test {

    /** @var list<string> what the handler saw, per call */
    public array $seen = [];

    private RequestDispatcher $dispatcher;

    protected function setUp(): void
    {
        // The final handler reports what request() and $_GET say; ?suspend=1 suspends its fiber
        // halfway, so that another request is handled meanwhile
        $this->dispatcher = new RequestDispatcher(new class($this) implements RequestHandlerInterface {
            public function __construct(private object $test) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $before = \mini\request()->getQueryParams()['id'] ?? '-';
                if (isset($request->getQueryParams()['suspend'])) {
                    \Fiber::suspend();
                }
                if (isset($request->getQueryParams()['throw'])) {
                    throw new \DomainException($request->getQueryParams()['throw']);
                }
                $after = (\mini\request()->getQueryParams()['id'] ?? '-') . '/' . ($_GET['id'] ?? '-');

                return new Response("$before $after");
            }
        });
        // Registered through the HttpDispatcher: the RequestDispatcher it delegates to gets it
        Mini::$mini->get(HttpDispatcher::class)->addMiddleware(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request)->withHeader('X-Middleware', 'yes');
            }
        });
        $this->dispatcher->addMiddleware(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request)->withHeader('X-Own-Middleware', 'yes');
            }
        });
        $this->dispatcher->registerExceptionConverter(function (\DomainException $e): ResponseInterface {
            return new Response('converted: ' . $e->getMessage(), [], 409);
        });
        \mini\bootstrap();
    }

    private function handle(string $target): ResponseInterface
    {
        return $this->dispatcher->handle(new ServerRequest('GET', $target, ''));
    }

    public function testHandleRunsTheMiddlewareAndTheHandler(): void
    {
        $response = $this->handle('/x?id=1');
        $this->assertSame('1 1/1', (string) $response->getBody());
        $this->assertSame('yes', $response->getHeaderLine('X-Own-Middleware'));
    }

    public function testMiddlewareRegisteredThroughHttpDispatcherReachesTheSharedPipeline(): void
    {
        $response = Mini::$mini->get(RequestDispatcher::class)->handle(new ServerRequest('GET', '/ping', ''));
        $this->assertSame('yes', $response->getHeaderLine('X-Middleware'));
    }

    public function testConcurrentRequestsInDifferentScopesSeeTheirOwnRequest(): void
    {
        // Two requests in two fibers, each suspended halfway while the other runs
        $a = new \Fiber(fn () => $this->handle('/x?id=a&suspend=1'));
        $b = new \Fiber(fn () => $this->handle('/x?id=b&suspend=1'));
        $a->start();
        $b->start();
        $a->resume();
        $b->resume();
        $this->assertSame('a a/a', (string) $a->getReturn()->getBody());
        $this->assertSame('b b/b', (string) $b->getReturn()->getBody());
    }

    public function testNothingOfARequestIsVisibleAfterHandleReturned(): void
    {
        $this->handle('/x?id=gone');
        $this->assertThrows(fn () => \mini\request(), \RuntimeException::class);
    }

    public function testWithinMakesARequestCurrentAgainAfterHandleReturned(): void
    {
        $request = new ServerRequest('GET', '/live?id=kept', '');
        $this->handle('/x?id=other');
        $this->assertSame('kept/kept', RequestDispatcher::within($request, fn () => \mini\request()->getQueryParams()['id'] . '/' . $_GET['id']));
        $this->assertThrows(fn () => \mini\request(), \RuntimeException::class);
    }

    public function testWithinIsRefusedWhileTheScopeHandlesARequest(): void
    {
        $dispatcher = new RequestDispatcher(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return RequestDispatcher::within($request, fn () => new Response('too early'));
            }
        });
        $this->assertThrows(fn () => $dispatcher->handle(new ServerRequest('GET', '/x', '')), \LogicException::class);
    }

    public function testEveryRequestStartsWithTheApplicationLocaleAndTimezone(): void
    {
        // Regression: the locale and timezone were set once per process. A request that chose
        // its user's locale left it to the next request, and a runtime that gives each request
        // a scope of its own (Swerve) gave every request the runtime's locale, not the app's.
        $dispatcher = new RequestDispatcher(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $seen = \Locale::getDefault() . ' ' . date_default_timezone_get();
                \Locale::setDefault('de_DE');
                date_default_timezone_set('Asia/Tokyo');
                return new Response($seen);
            }
        });
        $expected = Mini::$mini->locale . ' ' . Mini::$mini->timezone;
        $this->assertSame($expected, (string) $dispatcher->handle(new ServerRequest('GET', '/a', ''))->getBody());

        \Locale::setDefault('fr_FR');   // as a fresh scope of a coroutine runtime would have it
        $this->assertSame($expected, (string) $dispatcher->handle(new ServerRequest('GET', '/b', ''))->getBody());
    }

    public function testEveryRequestHasTheRequestProxies(): void
    {
        // Regression: the proxies were installed once per process, so in a runtime that gives
        // each request its own superglobals, $_SESSION was null from the second request on.
        $dispatcher = new RequestDispatcher(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(implode(' ', [get_debug_type($_GET), get_debug_type($_POST), get_debug_type($_COOKIE), get_debug_type($_SESSION ?? null), $_GET['id'] ?? '-']));
            }
        });
        $dispatcher->handle(new ServerRequest('GET', '/x?id=1', ''));

        $_GET = $_POST = $_COOKIE = [];   // a fresh scope's superglobals
        unset($_SESSION);
        $this->assertSame(
            'mini\Http\RequestGlobalProxy mini\Http\RequestGlobalProxy mini\Http\RequestGlobalProxy mini\Session\SessionProxy 2',
            (string) $dispatcher->handle(new ServerRequest('GET', '/x?id=2', ''))->getBody()
        );
    }

    public function testAConvertedExceptionBecomesItsResponse(): void
    {
        $response = $this->handle('/x?throw=nope');
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('converted: nope', (string) $response->getBody());
    }

    public function testAnUnconvertedExceptionIsThrownToTheCaller(): void
    {
        $dispatcher = new RequestDispatcher(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \LogicException('unhandled');
            }
        });
        $this->assertThrows(fn () => $dispatcher->handle(new ServerRequest('GET', '/', '')), \LogicException::class);
    }
};

exit($test->run());
