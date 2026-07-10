<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use ZaberDev\Lock\Exceptions\LockAcquisitionException;
use ZaberDev\Lock\Facades\Lock;

/**
 * Route middleware that acquires a distributed lock before controller execution and releases it upon completion.
 */
class RequireLock
{
    /**
     * Handle an incoming request by acquiring the specified lock and releasing it in finally.
     *
     * Syntax: middleware('lock:billing,60,cache')
     *
     * @param Closure(Request): Response $next
     *
     * @throws LockAcquisitionException
     */
    public function handle(Request $request, Closure $next, string $action, int $ttl = 60, ?string $driver = null): Response
    {
        $resolvedAction = $this->resolveAction($request, $action);
        $pending = Lock::for($resolvedAction)->ttl($ttl);

        if ($driver !== null && $driver !== '') {
            $pending->using($driver);
        }

        if (! $pending->acquire()) {
            throw new LockAcquisitionException($pending->info(), $resolvedAction);
        }

        try {
            return $next($request);
        } finally {
            $pending->release();
        }
    }

    /**
     * Resolve any dynamic route parameter placeholders inside the action string.
     */
    protected function resolveAction(Request $request, string $action): string
    {
        if (! str_contains($action, '{') || ! str_contains($action, '}')) {
            return $action;
        }

        if ($request->route()) {
            foreach ($request->route()->parameters() as $key => $value) {
                if (is_scalar($value)) {
                    $action = str_replace("{{$key}}", (string) $value, $action);
                } elseif (is_object($value) && method_exists($value, 'getKey')) {
                    $action = str_replace("{{$key}}", (string) $value->getKey(), $action);
                }
            }
        }

        return $action;
    }
}
