<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

/**
 * For the AAS mobile app (Android / iOS).
 * The app asks for a school code, then calls https://<code>.<domain>/api/public/app
 * to check the school exists and to show its name, logo and colour before login.
 */
class MobileController extends Controller
{
    /** GET /api/public/app (on a school's sub-domain) */
    public function config(): JsonResponse
    {
        $school = Tenant::school();
        if (! $school) {
            return response()->json(['message' => 'School code not found. Check the code and try again.'], 404);
        }
        if ($school->status !== 'active') {
            return response()->json(['message' => 'This school\'s account is suspended. Please contact the school.'], 403);
        }

        $logo = Setting::get('school_logo');
        $site = json_decode((string) Setting::get('website', ''), true) ?: [];

        return response()->json([
            'school' => [
                'name' => Setting::get('school_name') ?: $school->name,
                'campus_name' => $school->campus_name,
                'city' => $school->city,
                'code' => $school->subdomain,
                'type' => $school->type ?? 'school',
                'logo_url' => $logo ? Storage::disk('public')->url($logo) : null,
                'color' => $site['theme']['primary'] ?? '#4f46e5',
                'expired' => $school->isExpired(),
            ],
            'disabled_modules' => array_values((array) ($school->disabled_modules ?? [])),
            'currency' => Setting::get('currency', 'PKR'),
        ]);
    }
}
