<?php

namespace App\Providers;

use App\Domain\Tenancy\Http\Middleware\ResolveTenant;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureApiDocs();
    }

    /**
     * OpenAPI document (dedoc/scramble): /docs/api in local, exported to
     * frontend/openapi.json with `php artisan scramble:export`.
     */
    private function configureApiDocs(): void
    {
        Scramble::configure()
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->secure(SecurityScheme::http('bearer'));
            })
            ->withOperationTransformers(function (Operation $operation, RouteInfo $routeInfo): void {
                $resolvesTenant = collect($routeInfo->route->gatherMiddleware())
                    ->contains(fn (mixed $middleware): bool => is_string($middleware) && strtok($middleware, ':') === ResolveTenant::class);
                if (! $resolvesTenant) {
                    return;
                }

                $operation->addParameters([
                    Parameter::make(ResolveTenant::HEADER, 'header')
                        ->required(true)
                        ->description('Tenant slug (the subdomain the front is served from).')
                        ->setSchema(Schema::fromType(new StringType)),
                ]);
            });
    }
}
