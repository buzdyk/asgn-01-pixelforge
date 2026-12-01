<?php

namespace App\Http\Middleware;

use App\Credits\CreditLedger;
use App\Enums\CreditPack;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                // The display string of the balance (ADR 0004), never a number (ADR 0002). A closure,
                // so a partial reload that leaves it out runs no query; the read is shared with the
                // "Try again" flag of the rows.
                'balance' => fn (): ?string => $user instanceof User ? app(CreditLedger::class)->shownBalance($request, $user->id)->format() : null,
            ],
            // A constant: no query.
            'creditPacks' => CreditPack::options(),
        ];
    }
}
