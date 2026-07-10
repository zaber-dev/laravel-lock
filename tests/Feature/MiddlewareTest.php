<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use ZaberDev\Lock\Exceptions\LockAcquisitionException;
use ZaberDev\Lock\Facades\Lock;
use ZaberDev\Lock\Tests\TestCase;

class MiddlewareTest extends TestCase
{
    #[Test]
    public function route_middleware_acquires_lock_and_releases_upon_success(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        $router->get('/test-lock/{id}', function (Request $request) {
            $id = $request->route('id');
            // Check that during execution inside the route action, the lock is active!
            $this->assertTrue(Lock::for("process:{$id}")->using('cache')->isLocked());

            return response('success');
        })->middleware('lock:process:{id},10,cache');

        $response = $this->get('/test-lock/123');
        $response->assertStatus(200);
        $response->assertSee('success');

        // Verify lock is released automatically after response finishes
        $this->assertFalse(Lock::for('process:123')->using('cache')->isLocked());
    }

    #[Test]
    public function route_middleware_throws_exception_when_already_locked(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        $router->get('/test-locked', function () {
            return response('should not run');
        })->middleware('lock:busy_route,10,cache');

        // Pre-acquire lock
        $holder = Lock::for('busy_route')->using('cache')->ttl(30);
        $holder->acquire();

        $this->expectException(LockAcquisitionException::class);

        $this->withoutExceptionHandling();
        $this->get('/test-locked');
    }
}
