<?php

declare(strict_types=1);

namespace App\Console\Commands\Notificaties;

use App\Exceptions\NotificatiesHealthException;
use App\Models\ZgwAbonnement;
use App\Services\Notificaties\AbonnementCheckStatus;
use App\Services\Notificaties\AbonnementHealthCheck;
use App\Services\Notificaties\AbonnementRegistrar;
use App\Services\Notificaties\ConnectionSilenceCheck;
use App\Services\Notificaties\ConnectionSilenceStatus;
use App\Services\Notificaties\WebhookIngressHealthCheck;
use App\Services\Notificaties\WebhookIngressStatus;
use App\Services\Zgw\ZgwConnectionResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Sentry\State\Scope;
use Throwable;

use function Sentry\withScope;

/**
 * Asks, on a schedule, whether incoming notifications can still reach us, and
 * reports every answer that is not "yes" as a defect.
 *
 * The checks it runs already existed. What did not exist was anything asking
 * them: the abonnement health check had a single caller, a UI component bound to
 * a per-municipality connection row, which the shared connection does not have.
 * A check nothing invokes reports nothing, and a pipeline that has quietly
 * stopped delivering looks exactly like one with nothing to deliver.
 *
 * Findings leave through the exception handler so they surface wherever other
 * defects do, and the command exits non-zero so a failing scheduled run is a
 * second, independent place the fault shows up.
 *
 * Per connection it also asks whether notifications still arrive with that
 * connection's own credential ({@see ConnectionSilenceCheck}). A registration
 * can be perfect while the other side never delivers, and the shared ingress
 * check cannot see that as long as another connection keeps the webhook busy.
 *
 * Two outcomes are deliberately silent: a healthy abonnement, and a token inside
 * its renewal window, because that window is exactly when the renewal job acts.
 * Reporting a condition the system resolves by itself trains everyone to ignore
 * the report, which is the same failure in a new shape.
 */
class CheckZgwNotificatiesHealth extends Command
{
    /**
     * First element of the error-tracker fingerprint of every silence report.
     */
    public const SILENCE_FINGERPRINT = 'zgw-notificaties-silence';

    /**
     * Fingerprint key of the report that the silence check itself failed.
     */
    public const SILENCE_CHECK_FAILED = 'check_failed';

    protected $signature = 'app:check-zgw-notificaties
        {--connection= : Beperk tot één connectie (bijv. main of gemeente_5)}';

    protected $description = 'Controleert per ZGW-connectie of de Open Notificaties-koppeling nog werkt en meldt elk defect, zodat een weggevallen notificatiestroom niet stil blijft';

    public function handle(
        ZgwConnectionResolver $resolver,
        AbonnementHealthCheck $abonnementen,
        WebhookIngressHealthCheck $ingress,
        ConnectionSilenceCheck $silence,
    ): int {
        $connectionOption = $this->option('connection');
        $problems = 0;

        $connectionNames = AbonnementRegistrar::connectionNames(
            $resolver,
            is_string($connectionOption) ? $connectionOption : null,
        );

        foreach ($connectionNames as $connectionName) {
            $problems += $this->checkConnection($abonnementen, $silence, $connectionName);
        }

        $problems += $this->checkIngress($ingress);

        if ($problems === 0) {
            $this->info('Open Notificaties-koppeling in orde.');

            return self::SUCCESS;
        }

        $this->error("Open Notificaties-koppeling: {$problems} probleem/problemen gemeld.");

        return self::FAILURE;
    }

    /**
     * @return int the number of problems found for this connection
     */
    private function checkConnection(AbonnementHealthCheck $abonnementen, ConnectionSilenceCheck $silence, string $connectionName): int
    {
        try {
            $result = $abonnementen->run($connectionName);
        } catch (Throwable $exception) {
            // Failing to complete the check is itself something nobody would
            // otherwise notice, so it is reported instead of swallowed.
            $this->reportProblem(
                "[{$connectionName}] Controle van het Open Notificaties-abonnement mislukt: {$exception->getMessage()}",
                ['connection' => $connectionName],
            );

            return 1 + $this->checkSilence($silence, $connectionName);
        }

        // A connection served through another connection's abonnement has no
        // deliveries of its own to measure; they arrive with the other's token.
        if ($result->status->isDeliveredThroughAnotherConnection()) {
            $this->line("[{$connectionName}] ok");

            return 0;
        }

        if ($this->needsNoAttention($result->status)) {
            $this->line("[{$connectionName}] ok");

            return $this->checkSilence($silence, $connectionName);
        }

        // The expiry goes into the message itself, not only into the context,
        // so the error tracker sees a new issue that names the deadline.
        $deadline = $result->status === AbonnementCheckStatus::WebhookAuthMismatchExpiring && $result->expiresAt !== null
            ? " (token verloopt op {$result->expiresAt->format('Y-m-d H:i')} en wordt niet vernieuwd; registreer het abonnement opnieuw)"
            : '';

        $this->reportProblem(
            "[{$connectionName}] Open Notificaties-abonnement niet in orde: {$result->status->translationKey()}{$deadline}",
            array_filter([
                'connection' => $connectionName,
                'status' => $result->status->translationKey(),
                'missing_kanalen' => $result->missingKanalen === [] ? null : implode(',', $result->missingKanalen),
                'expires_at' => $result->expiresAt?->toIso8601String(),
            ], fn (?string $value): bool => $value !== null),
        );

        return 1 + $this->checkSilence($silence, $connectionName);
    }

    /**
     * Whether notifications still arrive with this connection's credential.
     *
     * The message names the connection and the kind of silence only; the moments
     * that explain it go into the context. A message with a date in it would make
     * the error tracker open a new issue every day for the same fault.
     *
     * @return int the number of problems found
     */
    private function checkSilence(ConnectionSilenceCheck $silence, string $connectionName): int
    {
        $abonnement = ZgwAbonnement::query()->where('connection', $connectionName)->first();

        // Without a row the abonnement check above has already reported it.
        if ($abonnement === null) {
            return 0;
        }

        try {
            $result = $silence->run($abonnement);
        } catch (Throwable $exception) {
            // The exception text stays out of the message: for a query error it
            // holds the SQL with its timestamps, which would leak schema detail
            // and open a new issue every day.
            $this->reportSilence(
                $connectionName,
                self::SILENCE_CHECK_FAILED,
                'Controle op ontvangen notificaties mislukt',
                [
                    'connection' => $connectionName,
                    'exception_class' => $exception::class,
                    'exception' => $exception->getMessage(),
                ],
            );

            return 1;
        }

        if ($result->status === ConnectionSilenceStatus::NotMeasurable) {
            // Not an alarm: the stamp can never arrive for this credential, so
            // silence would be reported forever. The shared ingress check still
            // covers it.
            $this->line("[{$connectionName}] {$result->status->description()}");

            return 0;
        }

        if (! $result->status->isProblem()) {
            $this->line("[{$connectionName}] notificaties ontvangen: ok");

            return 0;
        }

        $this->reportSilence(
            $connectionName,
            $result->status->key(),
            "Open Notificaties: {$result->status->description()}",
            array_filter([
                'connection' => $connectionName,
                'status' => $result->status->key(),
                'last_notification_at' => $result->lastNotificationAt?->toIso8601String(),
                'measured_since' => $result->measuredSince?->toIso8601String(),
                'oldest_unanswered_write_at' => $result->oldestUnansweredWriteAt?->toIso8601String(),
                'silence_days' => (string) ConnectionSilenceCheck::silenceDays(),
                'silence_after_write_hours' => (string) ConnectionSilenceCheck::silenceAfterWriteHours(),
            ], fn (?string $value): bool => $value !== null),
        );

        return 1;
    }

    /**
     * @return int the number of problems found on the shared webhook ingress
     */
    private function checkIngress(WebhookIngressHealthCheck $ingress): int
    {
        $status = $ingress->run();

        $message = match ($status) {
            WebhookIngressStatus::Rejecting => 'Open Notificaties-webhook wijst inkomende meldingen aanhoudend af.',
            WebhookIngressStatus::Silent => 'Open Notificaties-webhook heeft al langere tijd geen melding geaccepteerd terwijl er een abonnement geregistreerd staat.',
            WebhookIngressStatus::Healthy => null,
        };

        if ($message === null) {
            $this->line('[webhook] ok');

            return 0;
        }

        $this->reportProblem($message, ['ingress' => strtolower($status->name)]);

        return 1;
    }

    /**
     * Healthy needs nothing, a token inside its renewal window is what the
     * renewal job exists for, and a connection that receives its notifications
     * through another connection's abonnement is set up as intended, so none of
     * these counts as a defect.
     */
    private function needsNoAttention(AbonnementCheckStatus $status): bool
    {
        return $status === AbonnementCheckStatus::Healthy
            || $status === AbonnementCheckStatus::TokenExpiringSoon
            || $status->isDeliveredThroughAnotherConnection();
    }

    /**
     * Surface one finding: through the exception handler so it reaches the error
     * tracker, in the log so there is a local trail, and on the console so an
     * operator running this by hand sees it too.
     *
     * The context holds connection names, statuses and timestamps. No request
     * data passes through here.
     *
     * @param  array<string, string>  $context
     */
    private function reportProblem(string $message, array $context): void
    {
        Log::error($message, $context);

        report(new NotificatiesHealthException($message));

        $this->warn($message);
    }

    /**
     * Surface one finding of the silence check, as its own issue in the error
     * tracker per connection and status.
     *
     * The tracker groups an exception by its stack trace by default, and every
     * report leaves from the same line here, so without a fingerprint each
     * silent connection would disappear into one shared issue. The fingerprint
     * names the status and the connection; the message stays the same for every
     * connection, and the connection travels as a tag and in the context. The
     * scope only lives for this one report.
     *
     * @param  array<string, string>  $context
     */
    private function reportSilence(string $connectionName, string $statusKey, string $message, array $context): void
    {
        Log::error("[{$connectionName}] {$message}", $context);

        withScope(function (Scope $scope) use ($connectionName, $statusKey, $message, $context): void {
            $scope->setFingerprint([self::SILENCE_FINGERPRINT, $statusKey, $connectionName]);
            $scope->setTag('zgw_connection', $connectionName);
            $scope->setContext('zgw_notificaties', $context);

            report(new NotificatiesHealthException($message));
        });

        $this->warn("[{$connectionName}] {$message}");
    }
}
