<?php

namespace App\Models\Traits;

use App\Exceptions\OtpCooldownException;
use App\Exceptions\OtpMaxAttemptsException;
use App\Exceptions\OtpSendFailedException;
use App\Services\OtpService;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

trait MustVerifyPhoneTrait
{
    /**
     * Determine if the user has verified their phone number.
     */
    public function hasVerifiedPhone(): bool
    {
        return ! is_null($this->phone_verified_at);
    }

    /**
     * Mark the given user's phone as verified.
     */
    public function markPhoneAsVerified(): bool
    {
        return $this->forceFill([
            'phone_verified_at' => $this->freshTimestamp(),
        ])->save();
    }

    /**
     * Send the phone verification notification.
     *
     * Every log written while the OTP is being sent carries the `zalo_otp` context below.
     *
     * @return void
     */
    public function sendPhoneVerificationNotification()
    {
        $mode = app()->environment() === 'production' ? null : 'development';
        $phone = $this->getPhoneForVerification();

        Context::scope(function () use ($phone, $mode): void {
            try {
                app(OtpService::class)->sendOtp($phone, $mode);
            } catch (OtpCooldownException|OtpMaxAttemptsException|OtpSendFailedException $e) {
                throw $e;
            } catch (Throwable $e) {
                Log::error('Zalo OTP failed before it could be sent to '.$phone.': '.$e->getMessage(), [
                    'exception_class' => $e::class,
                    'location' => $e->getFile().':'.$e->getLine(),
                ]);

                throw $e;
            }
        }, [
            'zalo_otp' => [
                'user_id' => $this->getKey(),
                'stored_phone' => $this->phone,
                'country_code' => $this->country_code,
                'requested_phone' => $phone,
                'mode' => $mode,
                'app_env' => app()->environment(),
                'route' => request()->method().' '.request()->path(),
            ],
        ]);
    }

    /**
     * Get the phone number that should be used for verification.
     *
     * @return string
     */
    public function getPhoneForVerification()
    {
        $countryCode = $this->country_code ?? '+84';

        $phone = $this->phone;

        // if phone already starts with $+ or $countryCode, return it
        if (str_starts_with($phone, '+') || str_starts_with($phone, $countryCode)) {
            return $phone;
        }

        // if phone starts with 0, remove the 0
        if (str_starts_with($phone, '0')) {
            $phone = substr($phone, 1);
        }

        return $countryCode.$phone;
    }
}
