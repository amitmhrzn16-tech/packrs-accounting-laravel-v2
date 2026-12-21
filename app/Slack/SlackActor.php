<?php

namespace App\Slack;

use App\Models\SlackIdentity;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Make the rest of the app see the linked person, exactly as a browser
 * request from them would.
 *
 * Same four things AuthenticateMcpConnection sets for a connector, for the
 * same reasons: the request's user (every controller check), the auth guard's
 * user (the entry log's "performed by"), the current company (BelongsToCompany
 * scopes and the module switch), and Spatie's team (per-company roles). Plus
 * the identity itself on the request, so the entry log can say "via Slack".
 */
final class SlackActor
{
    public static function become(SlackIdentity $identity, ?Request $request = null): User
    {
        $user = $identity->user;
        $request ??= request();

        $request->setUserResolver(fn () => $user);
        Auth::setUser($user);
        app()->instance('currentCompany', $identity->company);
        setPermissionsTeamId($identity->company_id);
        $request->attributes->set('slack_identity', $identity);

        return $user;
    }

    /**
     * A request for a reused controller, carrying the same person.
     *
     * The attributes are copied so the controller's own entry log writes
     * still see the Slack identity — they read `request()`, which is the
     * outer request, but a controller may also pass its own along.
     */
    public static function subRequest(string $method, array $data = []): Request
    {
        $outer = request();
        $sub = Request::create('/', $method, $data);
        $sub->setUserResolver($outer->getUserResolver());
        $sub->attributes->add($outer->attributes->all());

        return $sub;
    }
}
