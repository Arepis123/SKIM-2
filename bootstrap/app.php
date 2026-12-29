<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\KeepNewestSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // A user deactivated in Super Admin > Users is signed out on their next request.
        $middleware->web(append: EnsureAccountIsActive::class);

        // Between the cookies and the session, whose cookie it may take off the answer.
        $middleware->web(append: KeepNewestSession::class);
        $middleware->prependToPriorityList(before: StartSession::class, prepend: KeepNewestSession::class);

        // Sidebar groups closed on this device: written in the browser (resources/js/sidebar-groups.js), so not encrypted.
        $middleware->encryptCookies(except: ['skim_sidebar_closed']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
