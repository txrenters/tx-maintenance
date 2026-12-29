<?php

namespace App\Http\Middleware;

use App\Http\Controllers\FeatureUpdatesController;
use App\Models\Technician;
use App\Models\WorkOrderNotes;
use App\Services\ActivityBoards;
use App\Services\HvacBoardNewCounter;
use App\Services\Security\BotCheck;
use App\Services\UnreadThreadCounter;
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

        $sharedData = parent::share($request);

        $userData = null;

        $twilio_phone_number = env('TWILIO_PHONE_NUMBER');
        $maintenance_twilio_phone_number = env('MAINTENANC_TWILIO_PHONE_NUMBER');
        $jobber_twilio_phone_number = env('TWILIO_PHONE_NUMBER');

        if ($request->user()) {
            $userData = $request->user()->only('id', 'name', 'email', 'phone', 'company', 'address', 'website', 'profile_photo_url') + [
                'roles' => $request->user()->roles->pluck('name'),
            ];

            // Add vendor-specific data if user has vendor role
            if ($request->user()->hasRole('vendor')) {
                $userData['vendor'] = $request->user()->vendor ?? null;
            }

            // The estimate calculator on the Vendor Edit tab is THMP's only:
            // its vendor login, or a listed staff login the crew works from.
            $userData['vendor_is_thmp'] = $request->user()->isThmpCrewLogin();

            if ($request->user()->hasRole('woc')) {
                $userData['woc'] = $request->user()->wocNumber->twilioPhoneNumber ?? null;
            }
        }

        return array_merge($sharedData, [
            'auth.user' => $userData,
            // Calculator rates for the THMP login, read from config so a rate
            // change is a setting, not a release.
            'vendorEstimateRates' => ($userData['vendor_is_thmp'] ?? false) ? [
                'labor_rate' => (float) config('services.vendor_estimate.labor_rate', 85),
                'material_tax_rate' => (float) config('services.vendor_estimate.material_tax_rate', 0.0825),
            ] : null,
            'twilio_phone_number' => $twilio_phone_number,
            'maintenance_twilio_phone_number' => $maintenance_twilio_phone_number,
            'jobber_twilio_phone_number' => $jobber_twilio_phone_number,
            'logo' => asset('tx-logo.webp'),
            'app_url' => env('APP_URL'),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
            // Drives the red badge on the Messages nav: threads holding a
            // message this user has not opened yet (Messenger semantics —
            // reading clears it, replying is not required). Only the staff who
            // see that nav pay for the query; cached per user for a minute.
            'unread_thread_count' => fn () => $request->user()?->hasAnyRole(['admin', 'woc'])
                ? app(UnreadThreadCounter::class)->cachedCountFor($request->user()->id)
                : 0,
            // Drives the badge on the What's New nav: release dates of every
            // shipped update, newest first; the layout counts the ones newer
            // than this browser's last visit to the page.
            'feature_update_dates' => fn () => $request->user()?->hasAnyRole(['admin', 'woc'])
                ? FeatureUpdatesController::updateDates()
                : [],
            // Drives the number beside HVAC in the sidebar: the work orders that
            // moved since this user last marked that board seen, so movement is
            // visible without opening the board. Staff only (vendors, tenants
            // and owners never pay for the query); cached per user for a minute.
            'hvac_board_new_count' => fn () => $request->user()?->seesHvacBoardActivity()
                ? app(HvacBoardNewCounter::class)->cachedCountFor($request->user())
                : 0,
            // The same number for the Tenant Easy Fix board.
            'easy_fix_board_new_count' => fn () => $request->user()?->seesEasyFixBoardActivity()
                ? app(HvacBoardNewCounter::class)->cachedCountFor($request->user(), ActivityBoards::EASY_FIX)
                : 0,
            // The names the note dialog makes a shared crew login (THMP's) pick
            // from before a note can be saved: the crew shares that one login,
            // so the picked name is the only record of who typed it. Empty for
            // everyone else (no picker), and until the note columns exist on
            // this database.
            'note_technicians' => fn () => WorkOrderNotes::asksTechnicianOf($request->user())
                ? Technician::noteAuthorOptions()
                : [],
            // Null while the check on the sign-in forms is off; see BotCheck.
            'botCheckSiteKey' => app(BotCheck::class)->siteKey(),
            // Shows "Staff: sign in with TR Staff Portal" on the login page.
            'portalEnabled' => (bool) config('portal.enabled'),
        ]);
    }
}
