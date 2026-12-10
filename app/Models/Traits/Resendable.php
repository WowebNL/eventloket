<?php

namespace App\Models\Traits;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

/**
 * An invite that can be sent again. The token stays the same, so an earlier
 * mail keeps working until its own signed link expires.
 */
trait Resendable
{
    /**
     * The mail that carries the link to accept this invite.
     */
    abstract public function inviteMail(): Mailable;

    /**
     * Send the invite again, with a fresh expiry period. The accept page and
     * the cleanup of expired invites both count from created_at, so a link
     * sent near the end of the period would otherwise expire right away.
     */
    public function resend(): void
    {
        $this->created_at = now();
        $this->save();

        Mail::to($this->email)->send($this->inviteMail());
    }
}
