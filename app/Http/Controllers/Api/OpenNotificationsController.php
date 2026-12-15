<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\IdentifyWebhookClient;
use App\Http\Requests\Api\OpenNotificationRequest;
use App\Jobs\ProcessOpenNotification;
use App\Listeners\LogZgwRequest;
use App\Models\ZgwAbonnement;
use App\Models\ZgwRequestLog;
use App\Models\ZgwWebhookIngressState;
use App\Services\Zgw\ZgwConnectionResolver;
use App\ValueObjects\OpenNotification;
use Illuminate\Support\Facades\Log;
use Throwable;

class OpenNotificationsController extends Controller
{
    public function __construct(private readonly ZgwConnectionResolver $connections) {}

    public function listen(OpenNotificationRequest $request): void
    {
        $data = $request->validated();

        $notification = new OpenNotification(
            actie: $data['actie'],
            kanaal: $data['kanaal'],
            resource: $data['resource'],
            hoofdObject: $data['hoofdObject'],
            resourceUrl: $data['resourceUrl'],
            aanmaakdatum: $data['aanmaakdatum'],
            // Carried through to the queued job: the kenmerken are what tells a
            // handler which connection owns the notification when several share
            // a host.
            kenmerken: OpenNotification::normaliseKenmerken($data['kenmerken'] ?? null),
            // Who called, established from the validated token rather than from
            // anything in the payload. A handler that acts irreversibly checks
            // this against the zaak's own connection.
            senderConnection: $this->senderConnection($request),
        );

        $this->logIncomingNotification($notification);

        dispatch(new ProcessOpenNotification($notification));

        // Stamp the ingress as working. This is the counterpart of the rejection
        // counter the middleware keeps: together they let the scheduled health
        // check tell a webhook that is simply quiet apart from one that is
        // refusing every delivery, which from the outside look the same.
        //
        // The notification is already queued at this point, so a failure to keep
        // score must not turn the delivery into an error: the sender would offer
        // it again and it would be processed twice. It is logged instead of
        // swallowed, because a record that silently stops updating is exactly the
        // blind spot this state exists to remove.
        try {
            ZgwWebhookIngressState::recordAccepted();
        } catch (Throwable $e) {
            Log::warning('Failed to record an accepted notification on the webhook ingress state.', ['exception' => $e->getMessage()]);
        }

        // The same, per connection: the ingress state above is one row for all
        // of them, so one connection that keeps delivering hides another that
        // never does. Only a verified sender is stamped; the URL in the payload
        // does not say who called. Same failure handling as above.
        if ($notification->senderConnection !== null) {
            try {
                ZgwAbonnement::recordNotificationFrom($notification->senderConnection);
            } catch (Throwable $e) {
                Log::warning('Failed to record an accepted notification on the abonnement of its connection.', ['exception' => $e->getMessage()]);
            }
        }
    }

    /**
     * The connection the calling credential belongs to, as established by
     * {@see IdentifyWebhookClient} from the verified credential. Null when the
     * credential matches no abonnement, which leaves the notification
     * unattributed.
     */
    private function senderConnection(OpenNotificationRequest $request): ?string
    {
        $connection = $request->attributes->get(IdentifyWebhookClient::CONNECTION_ATTRIBUTE);

        return is_string($connection) && $connection !== '' ? $connection : null;
    }

    /**
     * Record the received notification in the ZGW log so it shows up in the
     * connection's logboek alongside the outbound requests.
     *
     * Attribution follows the verified sender first. Only a notification without
     * one falls back to the hoofdObject URL, where a per-municipality connection
     * maps to that municipality's logboek and anything ambiguous to the shared
     * "main" connection. That fallback would put the traffic of a connection on a
     * shared or unknown host in main's logboek, so when it disagrees with the
     * sender, the disagreement is logged (connection names and channel only).
     *
     * A logging failure must never break the webhook.
     */
    private function logIncomingNotification(OpenNotification $notification): void
    {
        try {
            $connection = $this->logConnection($notification);

            ZgwRequestLog::create([
                'connection' => $connection,
                'municipality_id' => ZgwRequestLog::municipalityIdFromConnection($connection),
                'user_id' => null,
                'method' => 'NOTIFY',
                'resource' => $this->path($notification->resourceUrl),
                'status_code' => 200,
                'failed' => false,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to record an incoming ZGW notification log.', ['exception' => $e->getMessage()]);
        }
    }

    private function logConnection(OpenNotification $notification): string
    {
        $sender = $notification->senderConnection;

        if ($sender === null) {
            return $this->connections->forUrl($notification->hoofdObject);
        }

        // Only for the comparison below, so a failure here must not cost the row.
        try {
            $byUrl = $this->connections->forUrl($notification->hoofdObject);
        } catch (Throwable) {
            return $sender;
        }

        if ($byUrl !== $sender) {
            Log::info('Incoming ZGW notification attributed to its sender instead of the connection its URL resolves to.', [
                'sender_connection' => $sender,
                'url_connection' => $byUrl,
                'kanaal' => $notification->kanaal,
            ]);
        }

        return $sender;
    }

    /**
     * The URL path without its query string (which may carry personal data),
     * matching how outbound requests are stored by {@see LogZgwRequest}.
     */
    private function path(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : $uri;
    }
}
