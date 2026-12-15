<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Membership\MembershipTypeService;

/**
 * /membership — short public page showing what the club offers, the current
 * tier prices, and the "register → verify → pick a type → pay" path.
 *
 * Tier pricing is pulled from the same source the portal uses, so prospective
 * members see the real numbers on the public page instead of having to
 * register and verify their email just to find out what membership costs.
 */
class MembershipController extends Controller
{
    public function __invoke(MembershipTypeService $types)
    {
        return view('site.membership', [
            'types' => $types->activeForRegistration(),
        ]);
    }
}
