<?php

declare(strict_types=1);

namespace App\Jobs\Submit;

use App\Mail\SubmissionConfirmation;
use App\Models\Zaak;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Stuurt de bevestigingsmail naar de organisator. Wordt pas gedispatcht
 * door `GenerateSubmissionPdf` nadat de PDF klaar staat, zodat de mail
 * de PDF als bijlage kan meenemen.
 *
 * Als de organisator geen e-mailadres heeft, slaan we de verzending
 * stil over — OF kreeg ook niet op wonderbaarlijke wijze contact met
 * mensen zonder e-mail; we loggen dit als info voor traceerbaarheid.
 */
final class SendSubmissionConfirmationEmail implements ShouldQueue
{
    use Queueable;

    /**
     * Building the mail can read the application PDF from the Documenten API
     * (once the local copy is gone), so a short outage there must not use up
     * every attempt within seconds and cost the organiser the confirmation.
     */
    public int $tries = 4;

    /** @var list<int> seconds to wait before each retry */
    public array $backoff = [30, 120, 600];

    public function __construct(public readonly Zaak $zaak) {}

    public function handle(): void
    {
        $this->zaak->loadMissing(['organiserUser', 'zaaktype.municipality']);

        $user = $this->zaak->organiserUser;
        if (! $user || ! $user->email) {
            Log::info('SendSubmissionConfirmationEmail: geen e-mailadres voor organisator — overgeslagen', [
                'zaak_id' => $this->zaak->id,
                'public_id' => $this->zaak->public_id,
            ]);

            return;
        }

        Mail::to($user->email)->send(new SubmissionConfirmation($this->zaak));
    }
}
