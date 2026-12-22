<?php

namespace App\Mcp;

use App\Http\Middleware\EnsureSanctumUser;
use App\Http\Middleware\EnsureTwoFactorVerified;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Ask one of the app's own company routes, as the person who owns the connector.
 *
 * Not a shortcut to the controller: the route's own gates run first — company
 * access, the role cap, `module:` and `feature:` — because they are part of
 * the rule, and a gate added to a route tomorrow then applies here without
 * anybody remembering this file. Only what a connector answers for itself is
 * left out: signing in (the token did that), the browser session with its
 * second factor, and the per-user rate limits (`throttle:mcp` has its own).
 */
final class AppRoute
{
    public const PREFIX = 'api/companies/{companyId}';

    private const ANSWERED_BY_THE_CONNECTOR = [
        Authenticate::class,
        EnsureSanctumUser::class,
        EnsureTwoFactorVerified::class,
        EnsureFrontendRequestsAreStateful::class,
        ThrottleRequests::class,
        SecurityHeaders::class,
    ];

    /** The route as routes/api.php declares it, or null when there is none. */
    public static function find(string $method, string $uri): ?Route
    {
        $routes = app('router')->getRoutes()->getRoutesByMethod()[strtoupper($method)] ?? [];

        return $routes[self::PREFIX.$uri] ?? null;
    }

    /**
     * The `feature:` and `module:` gates a route declares.
     *
     * @return array{features: list<array{0: string, 1: string}>, modules: list<string>}
     */
    public static function gates(string $method, string $uri): array
    {
        $gates = ['features' => [], 'modules' => []];

        // A route that is not there has no gates either, and must not read as
        // one that anybody may open.
        $route = self::find($method, $uri)
            ?? throw new \LogicException("No route {$method} {$uri}.");

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_contains($middleware, ':')) {
                continue;
            }
            [$name, $arguments] = explode(':', $middleware, 2);
            $arguments = explode(',', $arguments);

            if ($name === 'feature') {
                $gates['features'][] = [$arguments[0], $arguments[1] ?? 'view'];
            } elseif ($name === 'module') {
                $gates['modules'][] = $arguments[0];
            }
        }

        return $gates;
    }

    /**
     * @param  string  $uri  as declared, after the company: "/vendors/{id}/statement"
     * @param  array<string, string>  $path  the {placeholders}, the company aside
     * @param  array<string, mixed>  $data  query for a GET, body for the rest
     * @return array<mixed> the decoded answer
     *
     * @throws HttpException when the app refuses, in the app's own words
     */
    public static function call(string $method, string $uri, array $path = [], array $data = []): array
    {
        $outer = request();
        /** @var User $user */
        $user = $outer->user();
        /** @var Company $company */
        $company = app('currentCompany');

        $route = self::find($method, $uri)
            ?? throw new \LogicException("No route {$method} {$uri}.");

        $url = self::PREFIX.$uri;
        foreach (['companyId' => $company->id] + $path as $name => $value) {
            if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $value)) {
                throw new \InvalidArgumentException("\"{$value}\" is not an id.");
            }
            $url = str_replace('{'.$name.'}', (string) $value, $url);
        }

        $request = Request::create('/'.$url, strtoupper($method), array_filter($data, fn ($v) => $v !== null));
        $request->headers->set('Accept', 'application/json');
        // The connector rides on the attributes, which is where the entry log
        // reads "via Claude" from.
        $request->attributes->add($outer->attributes->all());

        $signedInBefore = Auth::hasUser();

        try {
            // Swapped in, not just passed along: the controllers get their
            // request from the container, and so do paging and the entry log.
            app()->instance('request', $request);
            Auth::setUser($user);
            $request->setUserResolver(fn () => $user);
            $request->setRouteResolver(fn () => $route);
            $route->bind($request);

            $response = (new Pipeline(app()))
                ->send($request)
                ->through(self::gatesToRun($route))
                ->then(fn (Request $r) => Router::toResponse($r, $route->run()));
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();
        } catch (ModelNotFoundException) {
            throw new NotFoundHttpException('There is no such record in this company.');
        } finally {
            app()->instance('request', $outer);
            $outer->setUserResolver(fn () => $user);
            if (! $signedInBefore) {
                Auth::forgetUser();
            }
        }

        $body = json_decode((string) $response->getContent(), true);
        $body = is_array($body) ? $body : ['result' => $body];

        if ($response->getStatusCode() >= 400) {
            throw new HttpException(
                $response->getStatusCode(),
                (string) ($body['message'] ?? $body['error'] ?? 'The app refused this.'),
            );
        }

        return $body;
    }

    /** @return list<mixed> */
    private static function gatesToRun(Route $route): array
    {
        return array_values(array_filter(
            app('router')->gatherRouteMiddleware($route),
            function ($middleware) {
                if (! is_string($middleware)) {
                    return true;
                }
                $class = explode(':', $middleware, 2)[0];

                foreach (self::ANSWERED_BY_THE_CONNECTOR as $skipped) {
                    if (is_a($class, $skipped, true)) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }
}
