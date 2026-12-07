<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials without starting a stateful session.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticateUser(): User
    {
        $this->ensureIsNotRateLimited();

        $normalizedEmail = Str::lower(trim((string) $this->input('email')));
        $user = User::whereRaw('LOWER(email) = ?', [$normalizedEmail])->first();

        if (! $user || $user->password === null || ! Hash::check((string) $this->input('password'), $user->password)) {
            RateLimiter::hit($this->throttleKey(), 60);
            RateLimiter::hit($this->emailThrottleKey(), 900);

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->emailThrottleKey());

        return $user;
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticate(): void
    {
        $this->authenticateUser();
    }

    /**
     * Ensure the login request is not rate limited on either IP+email or email buckets.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        $ipLimited = RateLimiter::tooManyAttempts($this->throttleKey(), 5);
        $emailLimited = RateLimiter::tooManyAttempts($this->emailThrottleKey(), 15);

        if (! $ipLimited && ! $emailLimited) {
            return;
        }

        event(new Lockout($this));

        $seconds = max(
            $ipLimited ? RateLimiter::availableIn($this->throttleKey()) : 0,
            $emailLimited ? RateLimiter::availableIn($this->emailThrottleKey()) : 0
        );

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the IP + email rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower(trim((string) $this->input('email'))).'|'.$this->ip());
    }

    /**
     * Get the distributed brute-force rate limiting key per target email across IPs.
     */
    public function emailThrottleKey(): string
    {
        return 'login-email:'.sha1(Str::transliterate(Str::lower(trim((string) $this->input('email')))));
    }
}
