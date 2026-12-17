<?php

namespace mini\Router;

use mini\Mini;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Simple file-based router for Mini framework
 *
 * Maps URLs to route handler files in _routes/ directory:
 * - /users → _routes/users.php
 * - /api/posts → _routes/api/posts.php
 * - / → _routes/index.php
 *
 * The Router:
 * 1. Resolves request path to controller file
 * 2. Annotates request with route info
 * 3. Includes controller file
 * 4. Handles controller return value:
 *    - ResponseInterface → return it
 *    - RequestHandlerInterface → invoke it with the (prefix-scoped) request
 *    - Closure → wrapped in ConverterHandler (an inline RequestHandler)
 *    - ResponseAggregate → resolved via getResponse()
 *    - Anything else (including no return / direct output) → RuntimeException
 *
 * Route files declare WHAT handles a URL prefix — they must return a
 * PSR-15 RequestHandlerInterface or a PSR-7 ResponseInterface. Producing
 * output directly (echo/header) is an error: it ties the application to
 * one-process-per-request SAPIs and is not portable to Fiber-based
 * coroutine runtimes.
 *
 * Example controllers:
 * ```php
 * // _routes/users/__DEFAULT__.php - Mount a controller (pattern-based sub-routing)
 * <?php
 * return new UserController();
 *
 * // _routes/ping.php - Return a response directly
 * <?php
 * return new \mini\Http\Message\Response('pong');
 *
 * // _routes/time.php - Inline handler; return value converted via converters
 * <?php
 * return fn() => ['time' => date('c')];
 * ```
 */
class Router implements RequestHandlerInterface
{
    /** Maximum number of internal redirects before failing */
    private const MAX_REDIRECTS = 20;

    /**
     * Handle an HTTP request and return a response
     *
     * PSR-15 RequestHandlerInterface implementation.
     *
     * Supports internal routing via exceptions:
     * - Redirect: Simple path redirect (relative/absolute)
     * - Reroute: Pattern-based routing in __DEFAULT__.php
     *
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws RuntimeException If the route file does not return a valid handler or response
     * @throws \Throwable Any exception thrown by controller
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Iterative route resolution loop
        while (true) {
            // 1. Resolve request path to controller file
            $requestTarget = $request->getRequestTarget();
            $path = parse_url($requestTarget, PHP_URL_PATH) ?? '/';

            // Strip baseUrl path prefix if configured (for sub-directory mounting)
            $baseUrl = Mini::$mini?->baseUrl;
            $baseUrlPath = $baseUrl !== null ? (parse_url($baseUrl, PHP_URL_PATH) ?: '') : '';
            if ($baseUrlPath !== '' && str_starts_with($path, $baseUrlPath)) {
                $path = substr($path, strlen($baseUrlPath)) ?: '/';
            }

            // Check if this is an internal redirect (allows underscore-prefixed paths)
            $redirectCount = $request->getAttribute('mini.router.redirectCount', 0);

            $internalRequest = $redirectCount > 0;
            $pathComponents = [];
            $matchedUrlPrefix = null;
            $handlerFile = $this->resolveHandlerFile($path, $internalRequest, $resolvedPath, $pathComponents, $matchedUrlPrefix);

            // Preserve query string for redirects
            $query = $request->getUri()->getQuery();
            $queryString = $query ? '?' . $query : '';

            if ($handlerFile === null) {
                // Before throwing 404, check if alternate path (with/without trailing slash) would match
                if (!str_ends_with($path, '/')) {
                    // Try with trailing slash
                    $altFile = $this->resolveHandlerFile($path . '/', $internalRequest);
                    if ($altFile !== null) {
                        // Return 301 redirect to path with trailing slash
                        return new \mini\Http\Message\Response('', ['Location' => $baseUrlPath . $path . '/' . $queryString], 301);
                    }
                } elseif ($path !== '/') {
                    // Try without trailing slash
                    $altFile = $this->resolveHandlerFile(rtrim($path, '/'), $internalRequest);
                    if ($altFile !== null) {
                        // Return 301 redirect to path without trailing slash
                        return new \mini\Http\Message\Response('', ['Location' => $baseUrlPath . rtrim($path, '/') . $queryString], 301);
                    }
                }

                throw new \mini\Exceptions\NotFoundException("Not Found: $path");
            }

            // Enforce trailing slash consistency:
            // - index.php files should only handle paths WITH trailing slash
            // - non-index .php files should only handle paths WITHOUT trailing slash
            // - __DEFAULT__.php handles its own routing logic (no automatic redirects)
            $isIndexFile = str_ends_with($handlerFile, '/index.php');
            $isDefaultFile = str_ends_with($handlerFile, '/__DEFAULT__.php');
            $pathHasSlash = str_ends_with($path, '/');

            if ($isIndexFile && !$pathHasSlash) {
                // index.php matched a path without trailing slash - redirect to add slash
                return new \mini\Http\Message\Response('', ['Location' => $baseUrlPath . $path . '/' . $queryString], 301);
            } elseif (!$isIndexFile && !$isDefaultFile && $pathHasSlash && $path !== '/') {
                // Regular .php file matched a path with trailing slash - redirect to remove slash
                return new \mini\Http\Message\Response('', ['Location' => $baseUrlPath . rtrim($path, '/') . $queryString], 301);
            }

            // Additional check: if we found a handler via wildcard, check if alternate path has exact match
            // This handles cases like: /users/john/ matches users/_/index.php BUT users/john.php exists
            // In this case, redirect to /users/john (the more specific handler)
            $pathSegments = explode('/', trim($path, '/'));
            $lastSegment = end($pathSegments);
            $isWildcardMatch = $lastSegment !== '' && !str_contains($handlerFile, '/' . $lastSegment . '.php') && !str_contains($handlerFile, '/' . $lastSegment . '/');

            if ($isWildcardMatch) {
                if ($pathHasSlash && $path !== '/') {
                    // Current is wildcard with slash - check if non-slash version has exact match
                    $altFile = $this->resolveHandlerFile(rtrim($path, '/'), $internalRequest);
                    if ($altFile !== null && str_contains($altFile, '/' . $lastSegment . '.php')) {
                        // Alternate has exact match - redirect to it
                        return new \mini\Http\Message\Response('', ['Location' => $baseUrlPath . rtrim($path, '/') . $queryString], 301);
                    }
                } elseif (!$pathHasSlash) {
                    // Current is wildcard without slash - check if slash version has exact match
                    $altFile = $this->resolveHandlerFile($path . '/', $internalRequest);
                    if ($altFile !== null && str_contains($altFile, '/' . $lastSegment . '/')) {
                        // Alternate has exact match - redirect to it
                        return new \mini\Http\Message\Response('', ['Location' => $baseUrlPath . $path . '/' . $queryString], 301);
                    }
                }
            }

            // 2. Annotate request with route info
            $request = $request->withAttribute('mini.router.handlerFile', $handlerFile);
            $request = $request->withAttribute('mini.pathcomponents', $pathComponents);

            // Parse query string from request target and update query params explicitly
            // Query params are separate from request target per PSR-7, so we sync them here
            $requestTarget = $request->getRequestTarget();
            $queryString = parse_url($requestTarget, PHP_URL_QUERY);
            if ($queryString !== null && $queryString !== '') {
                parse_str($queryString, $queryParams);
                $request = $request->withQueryParams($queryParams);
            } elseif ($redirectCount > 0) {
                // If we redirected and there's no query string, clear query params
                $request = $request->withQueryParams([]);
            }

            // 3. Replace global request instance
            $this->replaceGlobalRequest($request);

            // 4. Include controller file and get return value
            //    Mount path is available on $this during require() so controllers can read it
            $this->mountPath = $resolvedPath !== null ? '/' . rtrim($resolvedPath, '/') : null;
            try {
                $returnValue = self::runControllerFile($handlerFile);
            } catch (Redirect $redirect) {
                if ($redirectCount > self::MAX_REDIRECTS) {
                    throw new \RuntimeException(
                        'Too many redirects (limit: ' . self::MAX_REDIRECTS . '). ' .
                        'Possible infinite redirect loop. Last target: ' . $redirect->target
                    );
                }

                // Handle Redirect: resolve target path and restart routing
                $request = $this->handleRedirect($request, $resolvedPath, $redirect->target);
                continue;

            } catch (Reroute $reroute) {
                if (!str_ends_with($handlerFile, '/__DEFAULT__.php')) {
                    throw new \RuntimeException("Can only use Reroute in __DEFAULT__ routes");
                }
                if ($redirectCount > self::MAX_REDIRECTS) {
                    throw new \RuntimeException(
                        'Too many internal redirects (limit: ' . self::MAX_REDIRECTS . '). ' .
                        'Possible infinite redirect loop in Reroute patterns.'
                    );
                }

                $request = $this->handleReroute($request, $resolvedPath, $reroute->routes);
                continue;
            } finally {
                $this->mountPath = null;
            }

            // 5. Route files must return something; require() returns 1 when
            //    the file has no return statement.
            if ($returnValue === null || $returnValue === 1) {
                throw new RuntimeException(
                    "Route file '$handlerFile' did not return a value. Route files must " .
                    'return a Psr\Http\Server\RequestHandlerInterface (e.g. a controller ' .
                    'extending mini\Controller\AbstractController) or a ' .
                    'Psr\Http\Message\ResponseInterface.'
                );
            }

            // 5b. ResponseAggregate → resolve to the actual response and let
            //     the rest of the dispatch chain handle it. Mirrors PHP's
            //     IteratorAggregate pattern.
            if ($returnValue instanceof \mini\Http\ResponseAggregate) {
                $returnValue = $returnValue->getResponse();
            }

            // 6. Check if return value is already a response
            if ($returnValue instanceof ResponseInterface) {
                return $returnValue;
            }

            // 7. Closure → wrap in ConverterHandler so it benefits from typed
            //    parameter injection ($_0/$_1 wildcards, request and container
            //    services by type). Lets routes write:
            //        return Mini::$mini->get(X::class)->method(...);
            if ($returnValue instanceof \Closure) {
                $returnValue = new \mini\Controller\ConverterHandler($returnValue);
            }

            // 8. Check if return value is a PSR-15 request handler
            if ($returnValue instanceof RequestHandlerInterface) {
                // Strip the matched URL prefix from the request target for
                // scoped routing — e.g. /tests/router/ matched at prefix
                // "/tests/router/" becomes /. Use $matchedUrlPrefix (a
                // literal URL) rather than $resolvedPath (a filesystem
                // path that may contain `_` wildcards) so wildcard mounts
                // strip the right number of characters.
                //
                // For root mounts ($matchedUrlPrefix === '/') the strip
                // is a no-op, but we still need this branch to rewrite
                // the request target — the original target still carries
                // the baseUrl path, and Controller\Router::match() will
                // be looking at the raw target, not our locally
                // baseUrl-stripped `$path`.
                if ($matchedUrlPrefix !== null) {
                    $stripLen = strlen(rtrim($matchedUrlPrefix, '/'));
                    $scopedPath = '/' . ltrim(substr($path, $stripLen), '/');
                    $queryString = parse_url($requestTarget, PHP_URL_QUERY);
                    $scopedRequestTarget = $scopedPath . ($queryString ? '?' . $queryString : '');
                    $request = $request->withRequestTarget($scopedRequestTarget);

                    // Store the route prefix for Controller\Router redirects.
                    // baseUrl path + matched literal URL prefix.
                    $routePrefix = $baseUrlPath . rtrim($matchedUrlPrefix, '/');
                    $request = $request->withAttribute('mini.router.routePrefix', $routePrefix);
                    // The request target before scoping, for handlers that forward the
                    // request elsewhere (reverse proxies).
                    $request = $request->withAttribute('mini.router.originalRequestTarget', $requestTarget);

                    // Update global request instance with scoped request target
                    $this->replaceGlobalRequest($request);
                }

                return $returnValue->handle($request);
            }

            // 8. Anything else is a contract violation
            throw new RuntimeException(
                "Route file '$handlerFile' returned " . get_debug_type($returnValue) . '. ' .
                'Route files must return a Psr\Http\Server\RequestHandlerInterface or a ' .
                'Psr\Http\Message\ResponseInterface. To return data, use a Closure ' .
                '(converted via the converter registry) or a controller method.'
            );
        }
    }

    /**
     * The mount path resolved by the file-based router for the current route file.
     * Available during require() of a route file and cleared immediately after.
     * e.g., for _routes/admin/composers/__DEFAULT__.php this is '/admin/composers'
     */
    public ?string $mountPath = null;

    private static function runControllerFile(string $filePath)
    {
        ob_start();
        try {
            $result = (static function() use ($filePath) { return require $filePath; })();
        } finally {
            $output = ob_get_clean();
        }
        if ($output !== '') {
            throw new RuntimeException(
                "Route file '$filePath' produced output directly (echo/print). " .
                'Route files must not produce output; they must return a ' .
                'Psr\Http\Server\RequestHandlerInterface or Psr\Http\Message\ResponseInterface.'
            );
        }
        return $result;
    }

    /**
     * Resolve request path to controller file. Supports internal redirects (allowing _* path components) if $internalRequest is true
     *
     * Tries multiple candidate files in order of specificity:
     * - /path → ["_routes/path.php", "_routes/__DEFAULT__.php"]
     * - /path/ → ["_routes/path/index.php", "_routes/path/__DEFAULT__.php", "_routes/__DEFAULT__.php"]
     * - /users/123/ → ["_routes/users/123/index.php", "_routes/users/123/__DEFAULT__.php", "_routes/users/__DEFAULT__.php", "_routes/__DEFAULT__.php"]
     *
     * Filesystem Wildcards:
     * - Use "_" as directory or file name to match any single path segment
     * - Exact matches take precedence over wildcard matches
     * - Captured values accessible via $_GET[0], $_GET[1], etc. (right to left - nearest wildcard is [0])
     * - Examples:
     *   - /users/123 → tries users/123.php, then users/_.php (captures "123" in $_GET[0])
     *   - /users/100/friendship/200 → tries exact path, then users/_/friendship/_.php ($_GET[0]="200", $_GET[1]="100")
     *
     * Security:
     * - Client requests: Path components starting with underscore are blocked (except via __DEFAULT__.php)
     * - Internal redirects: Underscore paths allowed (developer-controlled)
     * - Wildcard files (_/*.php) are internal-only (underscore prefix protection applies)
     *
     * @param string $path Request path (without query string)
     * @param bool $internalRequest Whether to allow underscore-prefixed paths
     * @param ?string $resolvedPath The path that was found the route registry
     * @param ?array $pathComponents Captured wildcard values (reversed: nearest wildcard is [0])
     * @return string|null Absolute path to controller file, or null if not found
     */
    private function resolveHandlerFile(
        string $path,
        bool $internalRequest = false,
        ?string &$resolvedPath = null,
        ?array &$pathComponents = null,
        ?string &$matchedUrlPrefix = null,
    ): ?string {
        if ($path === '' || $path[0] !== '/') {
            throw new \LogicException("Router::resolveHandlerFile expects absolute paths from the root of the router");
        }

        $isDir = substr($path, -1) === '/';
        $parts = explode("/", substr($path, 1));
        $partCount = count($parts);

        // validate path
        foreach ($parts as $i => $part) {
            if ($isDir && $i === $partCount - 1) {
                // empty as expected
            } elseif ($part === '' || (!$internalRequest && $part[0] === '_')) {
                return null;
            }
        }

        // Route file registry:
        $routes = Mini::$mini->paths->routes;

        // Try to match path with wildcards (filesystem-based wildcards using "_")
        // Build path segment by segment, trying exact match first, then "_" wildcard
        $matchedParts = [];
        $wildcardValues = [];

        // Get all possible base paths (primary + fallbacks)
        $basePaths = $routes->getPaths();

        // Match directory segments
        for ($i = 0; $i < $partCount - 1; $i++) {
            $segment = $parts[$i];
            $currentPath = implode("/", $matchedParts);

            $foundMatch = false;

            // Try exact match for this directory segment
            $candidateDir = ($currentPath !== '' ? $currentPath . '/' : '') . $segment;
            foreach ($basePaths as $basePath) {
                if (is_dir($basePath . '/' . $candidateDir)) {
                    $matchedParts[] = $segment;
                    $foundMatch = true;
                    break;
                }
            }

            if (!$foundMatch) {
                // Try wildcard directory "_"
                $wildcardDir = ($currentPath !== '' ? $currentPath . '/' : '') . '_';
                foreach ($basePaths as $basePath) {
                    if (is_dir($basePath . '/' . $wildcardDir)) {
                        $matchedParts[] = '_';
                        $wildcardValues[] = $segment;
                        $foundMatch = true;
                        break;
                    }
                }
            }

            if (!$foundMatch) {
                // No match found, stop trying file-based matching
                break;
            }
        }

        // If we successfully matched all directory segments, try to match the file
        if (count($matchedParts) === $partCount - 1) {
            $finalSegment = $parts[$partCount - 1];
            $basePath = implode("/", $matchedParts);

            if ($isDir) {
                // Request ends with /, look for index.php
                $exactFile = ($basePath !== '' ? $basePath . '/' : '') . $finalSegment . '/index.php';
                if (null !== ($match = $routes->findFirst($exactFile))) {
                    $resolvedPath = dirname($exactFile) . '/';
                    if ($resolvedPath === './') {
                        $resolvedPath = '';
                    }
                    $pathComponents = array_reverse($wildcardValues);
                    $matchedUrlPrefix = '/' . implode('/', $parts);
                    return $match;
                }

                // Try wildcard directory with index.php
                $wildcardFile = ($basePath !== '' ? $basePath . '/' : '') . '_/index.php';
                if (null !== ($match = $routes->findFirst($wildcardFile))) {
                    $resolvedPath = dirname($wildcardFile) . '/';
                    if ($resolvedPath === './') {
                        $resolvedPath = '';
                    }
                    $wildcardValues[] = $finalSegment;
                    $pathComponents = array_reverse($wildcardValues);
                    $matchedUrlPrefix = '/' . implode('/', $parts);
                    return $match;
                }
            } else {
                // Request without trailing slash, look for .php file
                $exactFile = ($basePath !== '' ? $basePath . '/' : '') . $finalSegment . '.php';
                if (null !== ($match = $routes->findFirst($exactFile))) {
                    $resolvedPath = dirname($exactFile) . '/';
                    if ($resolvedPath === './') {
                        $resolvedPath = '';
                    }
                    $pathComponents = array_reverse($wildcardValues);
                    $matchedUrlPrefix = '/' . implode('/', $parts);
                    return $match;
                }

                // Try wildcard file _.php
                $wildcardFile = ($basePath !== '' ? $basePath . '/' : '') . '_.php';
                if (null !== ($match = $routes->findFirst($wildcardFile))) {
                    $resolvedPath = dirname($wildcardFile) . '/';
                    if ($resolvedPath === './') {
                        $resolvedPath = '';
                    }
                    $wildcardValues[] = $finalSegment;
                    $pathComponents = array_reverse($wildcardValues);
                    $matchedUrlPrefix = '/' . implode('/', $parts);
                    return $match;
                }
            }
        }

        // No direct file match. Walk the matched wildcard prefix from longest
        // to shortest looking for __DEFAULT__.php. This lets a controller at a
        // parameterized prefix (e.g. _routes/orgs/_/members/__DEFAULT__.php)
        // own all sub-paths via attribute routing — same way a literal-prefix
        // controller (e.g. _routes/admin/users/__DEFAULT__.php) does today.
        //
        // $matchedParts contains '_' for wildcard slots; $wildcardValues is
        // in left-to-right capture order. For each prefix length, the
        // captures that survive are the ones from `_` slots within that
        // prefix; pathComponents returns them in nearest-wildcard-first
        // order, matching the convention used by the direct-match block.
        $walkedLen = count($matchedParts);
        for ($i = $walkedLen; $i >= 0; $i--) {
            $candidatePath = $i > 0
                ? implode('/', array_slice($matchedParts, 0, $i)) . '/__DEFAULT__.php'
                : '__DEFAULT__.php';
            if (null !== ($match = $routes->findFirst($candidatePath))) {
                $resolvedPath = $i > 0
                    ? implode('/', array_slice($matchedParts, 0, $i)) . '/'
                    : '';
                $wildcardsInPrefix = 0;
                for ($j = 0; $j < $i; $j++) {
                    if ($matchedParts[$j] === '_') {
                        $wildcardsInPrefix++;
                    }
                }
                $pathComponents = array_reverse(array_slice($wildcardValues, 0, $wildcardsInPrefix));
                $matchedUrlPrefix = $i > 0
                    ? '/' . implode('/', array_slice($parts, 0, $i)) . '/'
                    : '/';
                return $match;
            }
        }

        $resolvedPath = null;
        $pathComponents = [];
        $matchedUrlPrefix = null;

        return null;
    }

    /**
     * Handle Redirect exception
     *
     * Resolves the redirect target path (relative/absolute) and creates a new request.
     * Target is a REQUEST PATH, not a filename. Router will resolve it to a file.
     *
     * @param ServerRequestInterface $request Current request
     * @param string|null $currentFile Current controller file path
     * @param string $target Redirect target REQUEST PATH (e.g., "../_user?id=123")
     * @return ServerRequestInterface Updated request
     */
    private function handleRedirect(ServerRequestInterface $request, string $resolvedPath, string $target): ServerRequestInterface
    {

        $requestTarget = $request->getRequestTarget();

        $rtPath = new \mini\Util\Path('/' . $resolvedPath);

        // Split target into path and query string
        $targetParts = explode("?", $target, 2);
        $targetPath = $targetParts[0];
        $targetQuery = $targetParts[1] ?? '';

        // Resolve the new path
        $newPath = $rtPath->join($targetPath);

        // Build complete request target (path + query string)
        $newRequestTarget = (string) $newPath;
        if ($targetQuery !== '') {
            $newRequestTarget .= '?' . $targetQuery;
        }

        // Update request target
        $request = $this->incrementRedirectCount($request)->withRequestTarget($newRequestTarget);

        return $request;
    }

    /**
     * Handle Reroute exception
     *
     * Matches current path against patterns and resolves target.
     * Only valid from __DEFAULT__.php files.
     *
     * @param ServerRequestInterface $request Current request
     * @param string|null $resolvedPath The url path where rerouting happens from
     * @param array $routes Pattern => target mapping
     * @return ServerRequestInterface Updated request
     * @throws \RuntimeException If not called from __DEFAULT__.php
     */
    private function handleReroute(ServerRequestInterface $request, string $resolvedPath, array $routes): ServerRequestInterface
    {

        $requestTarget = $request->getRequestTarget();
        $partialRequestTarget = substr($requestTarget, strlen($resolvedPath));

        foreach ($routes as $pattern => $target) {
            if ($this->matchPattern($pattern, $partialRequestTarget, $matches)) {

                if ($target instanceof \Closure) {
                    try {
                        $target = $this->injectRunClosure($target, $matches);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException("Reroute handlers must not throw exceptions; they must return a string path which will be resolved from the directory of the __DEFAULT__.php file (query parameters can be included): Example target: '../other-dir/_custom-handler?id=123' (relative or absolute path allowed), query parameters optional. Exception received:\n$e");
                    }
                } elseif (is_string($target)) {
                } else {
                    throw new \RuntimeException("Reroute target must be Closure or string, got " . get_debug_type($target));
                }

                return $this->handleRedirect($request, $resolvedPath, $target);
            }
        }

        throw new \mini\Exceptions\NotFoundException("No route pattern matched: $partialRequestTarget");
    }

    private function injectRunClosure(\Closure $target, array $vars): string {
        $rf = new \ReflectionFunction($target);

        $finalArgs = [];

        foreach ($rf->getParameters() as $rp) {
            if (\array_key_exists($rp->name, $vars)) {
                $finalArgs[] = $vars[$rp->name];
            } else {
                throw new \InvalidArgumentException("Unable to inject parameter named '" . $rp->name . "'");
            }
        }

        return $target(...$finalArgs);
    }

    /**
     * Resolve redirect path (relative/absolute)
     *
     * @param string|null $currentFile Current file absolute path
     * @param string $target Target path
     * @return string Resolved path
     */
    private function resolveRedirectPath(?string $currentFile, string $target): string
    {
        // Absolute path
        if (str_starts_with($target, '/')) {
            return $target;
        }

        // Relative path - resolve from current file's directory
        if ($currentFile !== null) {
            $currentDir = dirname($currentFile);
            $routesDir = Mini::$mini->paths->routes->getPaths()[0] ?? Mini::$mini->root . '/_routes';

            // Get relative path from routes dir
            $relativeDir = str_replace($routesDir, '', $currentDir);
            $relativeDir = trim($relativeDir, '/');

            // Resolve ../ and ./
            $parts = $relativeDir !== '' ? explode('/', $relativeDir) : [];
            $targetParts = explode('/', $target);

            foreach ($targetParts as $part) {
                if ($part === '..') {
                    array_pop($parts);
                } elseif ($part !== '.' && $part !== '') {
                    $parts[] = $part;
                }
            }

            return '/' . implode('/', $parts);
        }

        return '/' . ltrim($target, '/');
    }

    /**
     * Match a route pattern against a path
     *
     * Pattern matching supports:
     * - Exact match: `/users` matches `/users`
     * - Simple placeholder: `/{id}` matches `/123` (captures single segment, no slashes)
     * - Constrained placeholder: `/{id:\d+}` matches `/123` but not `/abc`
     * - Greedy placeholder: `/{path:.*}` matches `/foo/bar/baz` (captures everything including slashes)
     *
     * Examples:
     * - `/{id}` → matches `/123`, captures `['id' => '123']`
     * - `/{id:\d+}` → matches `/123`, not `/abc`
     * - `/{page:.*}` → matches `/foo/bar`, captures `['page' => 'foo/bar']`
     * - `/users/{id}/posts/{slug:.*}` → matches `/users/42/posts/hello/world`
     *
     * @param string $pattern Route pattern with optional placeholders
     * @param string $path Request path to match
     * @param array &$matches Output array of captured parameters
     * @return bool True if pattern matches, false otherwise
     */
    private function matchPattern(string $pattern, string $path, ?array &$matches = null): bool
    {
        // Exact match
        if ($pattern === $path) {
            $matches = [];
            return true;
        }

        // Convert pattern to regex, supporting {name:regex} syntax
        $regex = preg_replace_callback(
            '/\{(\w+)(?::([^}]+))?\}/',
            function ($m) {
                $name = $m[1];
                $constraint = $m[2] ?? '[^/]+';  // Default: match anything except slashes
                return '(?P<' . $name . '>' . $constraint . ')';
            },
            $pattern
        );

        // Escape forward slashes and other regex special chars in the static parts
        $regex = '#^' . $regex . '$#';

        if (preg_match($regex, $path, $m)) {
            // Filter to only named captures (string keys)
            $matches = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return true;
        }

        return false;
    }

    /**
     * Resolve reroute target
     *
     * @param mixed $target Target (string, Closure, ResponseInterface, etc.)
     * @param array $matches Pattern matches
     * @param string $baseDir Base directory for relative paths
     * @return string Resolved target path
     */
    private function resolveRerouteTarget(mixed $target, array $matches, string $baseDir): string
    {
        // Closure - invoke with matches
        if ($target instanceof \Closure) {
            $target = $target(...array_values($matches));
        }

        // Must be string at this point
        if (!is_string($target)) {
            throw new \RuntimeException('Reroute target must resolve to a string path');
        }

        // Resolve relative to __DEFAULT__.php directory
        if (!str_starts_with($target, '/')) {
            $routesDir = Mini::$mini->paths->routes->getPaths()[0] ?? Mini::$mini->root . '/_routes';
            $relativeDir = str_replace($routesDir, '', $baseDir);
            $target = '/' . trim($relativeDir, '/') . '/' . ltrim($target, '/');
        }

        return $target;
    }

    /**
     * Replace the global request instance
     *
     * Uses the callback provided by HttpDispatcher to update the current request.
     * This allows controllers to see updated request with route attributes and
     * redirected paths.
     *
     * @param ServerRequestInterface $request
     * @return void
     */
    private function replaceGlobalRequest(ServerRequestInterface $request): void
    {
        $callback = $request->getAttribute('mini.dispatcher.replaceRequest');
        if ($callback instanceof \Closure) {
            $callback($request);
        }
    }

    private function incrementRedirectCount(ServerRequestInterface $request): ServerRequestInterface {
        return $request->withAttribute('mini.router.redirectCount', 1 + $request->getAttribute('mini.router.redirectCount', 0));
    }
}
