<?php

namespace App\Services;

use App\Settings\AppSettings;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ZaloService
{
    protected AppSettings $appSettings;

    protected string $zaloToken;

    protected string $refreshToken;

    protected string $zaloAppSecret;

    protected string $zaloZNSTemplateApiUrl = 'https://business.openapi.zalo.me/message/template';

    protected string $zaloGetAccessTokenApiUrl = 'https://oauth.zaloapp.com/v4/oa/access_token';

    protected string $adminPhone;

    /**
     * Every HTTP call made to Zalo for the current operation, kept so a failure can be logged with its full history.
     *
     * @var list<array<string, mixed>>
     */
    protected array $requestTrail = [];

    public function __construct(AppSettings $appSettings)
    {
        $this->appSettings = $appSettings;
        $this->zaloToken = $appSettings->app_zalo_token;
        $this->refreshToken = $appSettings->app_zalo_refresh_token;
        $this->zaloAppSecret = $appSettings->app_zalo_app_secret;
        $this->adminPhone = $appSettings->app_zalo_admin_phone;
    }

    /**
     * Send a template message to a Zalo user via phone number
     */
    public function sendMessage(string $phone, ?string $mode, string $templateId, array $templateData): array
    {
        $payload = [
            'mode' => $mode,
            'phone' => $phone,
            'template_id' => $templateId,
            'template_data' => $templateData,
            'tracking_id' => uniqid('msg_'),
        ];

        $result = [];
        $this->requestTrail = [];

        try {
            $result = $this->sendTemplateMessageRequest($payload);

            if (isset($result['error']) && $result['error'] === -124) {
                $tokenResponse = $this->getNewAccessToken();

                if (! isset($tokenResponse['access_token'])) {
                    Log::error(
                        'Unable to refresh Zalo access token. Message was not retried for '.$phone.' with template '.$templateId.'. '.$this->summarizeLastRequest(),
                        $this->messageLogContext($payload)
                    );

                    return $result;
                }

                Log::info('Access token refreshed. Retrying Zalo message once to '.$phone.' with template '.$templateId);

                $result = $this->sendTemplateMessageRequest($payload);
            }

            if ($this->isSuccessful($result)) {
                Log::info('Zalo message sent to '.$phone.' with template '.$templateId, $this->messageLogContext($payload));
            } else {
                Log::error(
                    'Zalo message failed to send to '.$phone.' with template '.$templateId.'. '.$this->summarizeLastRequest(),
                    $this->messageLogContext($payload)
                );
            }

            return $result;
        } catch (\Exception $e) {
            Log::error(
                'Exception while sending Zalo message to '.$phone.' with template '.$templateId.': '.$this->redactSecrets($e->getMessage()),
                [...$this->messageLogContext($payload), 'exception_details' => $this->describeException($e)]
            );

            return [
                'error' => 'Exception while sending Zalo message: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Determine whether Zalo accepted the message, based on the response returned by sendMessage()
     *
     * @param  array<string, mixed>  $response
     */
    public function isSuccessful(array $response): bool
    {
        return in_array($response['error'] ?? null, [0, '0'], true);
    }

    /**
     * Get a new access token using the refresh token
     */
    public function getNewAccessToken(): array
    {
        $payload = [
            'refresh_token' => $this->refreshToken,
            'app_id' => $this->appSettings->app_zalo_app_id,
            'grant_type' => 'refresh_token',
        ];

        $response = $this->recordRequest(
            'refresh_access_token',
            $this->zaloGetAccessTokenApiUrl,
            [
                'app_id' => $payload['app_id'],
                'refresh_token' => $this->fingerprint($this->refreshToken),
                'app_secret' => $this->fingerprint($this->zaloAppSecret),
            ],
            fn (): Response => Http::withHeaders([
                'secret_key' => $this->zaloAppSecret,
            ])
                ->asForm()
                ->post($this->zaloGetAccessTokenApiUrl, $payload)
        );

        $data = $response->json() ?? [];

        if (isset($data['access_token'])) {
            $this->appSettings->app_zalo_token = $data['access_token'];
            $this->zaloToken = $data['access_token'];

            if (isset($data['refresh_token'])) {
                $this->appSettings->app_zalo_refresh_token = $data['refresh_token'];
                $this->refreshToken = $data['refresh_token'];
            }

            $this->appSettings->save();
        } else {
            Log::error(
                'Zalo refused to issue a new access token. '.$this->summarizeLastRequest(),
                ['request' => end($this->requestTrail)]
            );
        }

        return $data;
    }

    /**
     * Send the template message request to Zalo.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function sendTemplateMessageRequest(array $payload): array
    {
        $response = $this->recordRequest(
            'send_template_message',
            $this->zaloZNSTemplateApiUrl,
            ['access_token' => $this->fingerprint($this->zaloToken)],
            fn (): Response => Http::withHeaders([
                'access_token' => $this->zaloToken,
            ])
                ->asJson()
                ->post($this->zaloZNSTemplateApiUrl, $payload)
        );

        return $response->json() ?? [];
    }

    /**
     * Run an HTTP call to Zalo and keep its outcome in the request trail.
     *
     * @param  array<string, mixed>  $credentials  Credentials used by the call, already fingerprinted
     * @param  callable(): Response  $send
     */
    protected function recordRequest(string $step, string $url, array $credentials, callable $send): Response
    {
        $startedAt = microtime(true);
        $entry = [
            'step' => $step,
            'url' => $url,
            'credentials' => $credentials,
        ];

        try {
            $response = $send();
        } catch (Throwable $e) {
            $this->requestTrail[] = [
                ...$entry,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
                'http_status' => null,
                'response' => null,
                'request_error' => $e::class.': '.$this->redactSecrets($e->getMessage()),
            ];

            throw $e;
        }

        $this->requestTrail[] = [
            ...$entry,
            'duration_ms' => $this->elapsedMilliseconds($startedAt),
            'http_status' => $response->status(),
            'content_type' => $response->header('Content-Type'),
            'response' => $this->sanitizeResponse($response),
        ];

        return $response;
    }

    /**
     * Build the log context of a message, without the OTP or any other template value.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function messageLogContext(array $payload): array
    {
        return [
            'tracking_id' => $payload['tracking_id'],
            'phone' => $payload['phone'],
            'mode' => $payload['mode'],
            'template_id' => $payload['template_id'],
            'template_fields' => array_keys($payload['template_data']),
            'app_id' => $this->appSettings->app_zalo_app_id,
            'requests' => $this->requestTrail,
        ];
    }

    /**
     * Describe the last call to Zalo in one line, so the reason is readable from the log title.
     *
     * The title must not contain JSON: the admin log viewer shows the first JSON object of an entry as its context.
     */
    protected function summarizeLastRequest(): string
    {
        $request = end($this->requestTrail);

        if ($request === false) {
            return 'No request reached Zalo.';
        }

        $reason = is_array($request['response'])
            ? collect($request['response'])
                ->only(['error', 'error_name', 'error_reason', 'error_description', 'message'])
                ->filter(fn (mixed $value): bool => is_scalar($value))
                ->map(fn (mixed $value, string $key): string => $key.': '.$value)
                ->implode(', ')
            : 'response is not valid JSON';

        return 'Step: '.$request['step']
            .', HTTP status: '.$request['http_status']
            .', '.($reason ?: 'no error details returned');
    }

    /**
     * Get the response body in a form that is safe to log. Falls back to the raw body when it is not JSON.
     *
     * @return array<string, mixed>|string
     */
    protected function sanitizeResponse(Response $response): array|string
    {
        $data = $response->json();

        if (! is_array($data)) {
            return $this->redactSecrets(Str::limit($response->body(), 2000));
        }

        foreach (['access_token', 'refresh_token'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = '[REDACTED]';
            }
        }

        return $data;
    }

    /**
     * Describe an exception. The trace only keeps application frames and leaves out the call arguments, which may hold secrets.
     *
     * @return array<string, mixed>
     */
    protected function describeException(Throwable $e): array
    {
        $previous = $e->getPrevious();
        $applicationFrames = array_filter(
            $e->getTrace(),
            fn (array $frame): bool => isset($frame['file']) && ! str_starts_with($frame['file'], base_path('vendor'))
        );

        return [
            'class' => $e::class,
            'code' => $e->getCode(),
            'message' => $this->redactSecrets($e->getMessage()),
            'location' => $e->getFile().':'.$e->getLine(),
            'previous' => $previous ? $previous::class.': '.$this->redactSecrets($previous->getMessage()) : null,
            'trace' => array_map(
                fn (array $frame): string => $frame['file'].':'.$frame['line'].' '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'],
                array_slice($applicationFrames, 0, 15)
            ),
        ];
    }

    /**
     * Identify a credential in the logs without exposing it, so two log entries can be compared.
     */
    protected function fingerprint(string $secret): string
    {
        if ($secret === '') {
            return 'EMPTY';
        }

        return 'sha256:'.substr(hash('sha256', $secret), 0, 10).' (length '.strlen($secret).')';
    }

    protected function redactSecrets(string $text): string
    {
        return str_replace(
            array_filter([$this->zaloToken, $this->refreshToken, $this->zaloAppSecret]),
            '[REDACTED]',
            $text
        );
    }

    protected function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
