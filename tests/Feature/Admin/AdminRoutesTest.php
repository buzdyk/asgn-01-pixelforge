<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * The routes under admin/ that lack can:admin, as "METHOD uri".
 *
 * @return list<string>
 */
function adminRoutesWithoutGate(): array
{
    return array_values(collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => $route->uri() === 'admin' || str_starts_with($route->uri(), 'admin/'))
        ->reject(fn (RoutingRoute $route): bool => in_array('can:admin', $route->gatherMiddleware(), true))
        ->map(fn (RoutingRoute $route): string => implode('|', $route->methods()).' '.$route->uri())
        ->all());
}

test('each route under admin/ has can:admin', function () {
    expect(Route::getRoutes()->getByName('admin.index'))->not->toBeNull()
        ->and(adminRoutesWithoutGate())->toBe([]);
});

test('the walk catches an admin route outside the group', function () {
    Route::get('admin/leak', fn () => 'leak')->middleware('auth');
    Route::getRoutes()->refreshNameLookups();

    expect(adminRoutesWithoutGate())->toBe(['GET|HEAD admin/leak']);
});
