<?php

namespace App\Models;

use App\Support\Email;
use Illuminate\Database\Eloquent\Model;

/**
 * An address that permanently bounced or reported our email as spam. Transactional
 * notices skip it (protecting sender reputation); OTP emails are still attempted
 * because the person explicitly asked for one, and verifying an email OTP lifts it.
 */
class EmailSuppression extends Model
{
    protected $guarded = ['id'];

    public static function isSuppressed(?string $email): bool
    {
        $email = Email::normalize($email);

        return $email !== null && static::query()->where('email', $email)->exists();
    }

    public static function suppress(string $email, string $reason, string $provider, ?string $detail = null): void
    {
        $email = Email::normalize($email);
        if ($email === null) {
            return;
        }

        static::query()->updateOrCreate(['email' => $email], [
            'reason' => $reason,
            'provider' => $provider,
            'detail' => $detail !== null ? mb_substr($detail, 0, 255) : null,
        ]);
    }

    public static function lift(?string $email): void
    {
        if (($email = Email::normalize($email)) !== null) {
            static::query()->where('email', $email)->delete();
        }
    }
}
