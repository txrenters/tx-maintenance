<?php

use App\Http\Middleware\CompressResponse;
use App\Http\Middleware\EnsureHasAccess;
use App\Http\Middleware\EnsurePortalToken;
use App\Http\Middleware\EnsurePortalWorkOrderIsOpen;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveJobberPortalToken;
use App\Http\Middleware\ResolveOwnerPortalToken;
use App\Http\Middleware\ResolveTenantPortalToken;
use App\Http\Middleware\ResolveVendorAccountToken;
use App\Http\Middleware\ResolveVendorPortalToken;
use App\Http\Middleware\UpgradeToHttpsUnderNgrok;
use App\Http\Middleware\ValidateApiKey;
use App\PortalSso\EnsurePortalSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

ini_set('memory_limit', '256M');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,

            UpgradeToHttpsUnderNgrok::class,
            // Staff sessions re-check with the TR Staff Portal every few minutes.
            EnsurePortalSession::class,
        ]);

        // The portal posts signed logout tokens server-to-server; the signature replaces CSRF.
        $middleware->validateCsrfTokens(except: ['auth/portal/backchannel-logout']);

        // Our own proxies only: this machine and Docker's networks. Trusting every
        // address would let a visitor choose the one that rate limits see.
        $middleware->trustProxies(at: ['127.0.0.0/8', '172.16.0.0/12']);

        // Outermost so it compresses every text response (web + api) after the
        // rest of the stack has produced it.
        $middleware->prepend(CompressResponse::class);

        // Disable string trimming for building custom fields API to preserve trailing spaces
        // (needed for PropertyWare API compatibility, e.g., "By Owner " for Debris Removal)
        $middleware->trimStrings(except: [
            fn (Request $request) => $request->is('api/buildings/*/update-custom-fields'),
        ]);

        $middleware->alias([
            'access' => EnsureHasAccess::class,
            'api.key' => ValidateApiKey::class,
            'vendor.portal' => ResolveVendorPortalToken::class,
            'jobber.portal' => ResolveJobberPortalToken::class,
            'vendor.account' => ResolveVendorAccountToken::class,
            'tenant.portal' => ResolveTenantPortalToken::class,
            'owner.portal' => ResolveOwnerPortalToken::class,
            'portal.open' => EnsurePortalWorkOrderIsOpen::class,
            'portal.token' => EnsurePortalToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if (! app()->environment(['local', 'testing']) && in_array($response->getStatusCode(), [500, 503, 404, 403])) {
                return Inertia::render('Error', ['status' => $response->getStatusCode()])
                    ->toResponse($request)
                    ->setStatusCode($response->getStatusCode());
            } elseif ($response->getStatusCode() === 419) {
                return back()->with([
                    'message' => 'The page expired, please try again.',
                ]);
            }

            return $response;
        });
    })->create();
