<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\OtpCooldownException;
use App\Exceptions\OtpMaxAttemptsException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PhoneVerificationNotificationController extends Controller
{
    /**
     * Send a new phone verification notification.
     */
    public function store(Request $request): RedirectResponse
    {
        if ($request->user()->hasVerifiedPhone()) {
            return redirect()->intended(route('home', absolute: false));
        }

        try {
            $request->user()->sendPhoneVerificationNotification();

            return back()->with('status', 'verification-link-sent');
        } catch (OtpMaxAttemptsException $e) {
            return back()->withErrors(['otp' => __('OTP Max Attempts', ['hours' => (int) $e->getMessage()])]);
        } catch (OtpCooldownException $e) {
            return back()->withErrors(['otp' => __('Resend OTP wait', ['seconds' => (int) $e->getMessage()])]);
        } catch (\Exception $e) {
            return back()->withErrors(['otp' => $e->getMessage()]);
        }
    }
}
