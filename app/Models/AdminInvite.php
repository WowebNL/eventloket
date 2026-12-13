<?php

namespace App\Models;

use App\Mail\AdminInviteMail;
use App\Models\Traits\Expirable;
use App\Models\Traits\NormalisesEmail;
use App\Models\Traits\Resendable;
use Database\Factories\AdminInviteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;

class AdminInvite extends Model
{
    /** @use HasFactory<AdminInviteFactory> */
    use Expirable, HasFactory, NormalisesEmail, Resendable;

    protected $fillable = [
        'name',
        'email',
        'token',
    ];

    protected $hidden = [
        'token',
    ];

    public function inviteMail(): Mailable
    {
        return new AdminInviteMail($this);
    }
}
