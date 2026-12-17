<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserLegalAcceptance;
use App\Models\UserPinSetupToken;
use App\Models\WhatsAppSetting;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use App\Services\WhatsApp\WhatsAppDestinationResolver;
use App\Services\WhatsApp\WhatsAppTemplateParameterResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PinSetupTokenService
{
    public const PURPOSE_SYSTEM_USER_ACTIVATION = 'system_user_activation';

    public const PURPOSE_ACTIVATION = 'activation';

    public const PURPOSE_RESET = 'reset';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_USED = 'used';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_INVALID = 'invalid';

    public function __construct(
        private readonly WhatsAppCloudApiService $whatsAppService,
        private readonly WhatsAppDestinationResolver $destinationResolver,
        private readonly WhatsAppTemplateParameterResolver $parameterResolver
    ) {}

    /**
     * Generate a setup link and attempt WhatsApp template delivery.
     *
     * @return array{
     *     url: string,
     *     expires_at: Carbon,
     *     whatsapp: array{attempted: bool, ok: bool, reason?: string, status?: int}
     * }
     */
    public function generateSetupLink(
        User $user,
        ?User $createdBy = null,
        string $purpose = self::PURPOSE_ACTIVATION,
        bool $deliverWhatsApp = true
    ): array {
        $token = $this->createToken($user, $createdBy);
        $url = route('pin.setup', ['token' => $token['plain_text_token']]);
        $whatsAppDelivery = $deliverWhatsApp
            ? $this->sendWhatsAppTemplate(
                user: $user,
                plainTextToken: $token['plain_text_token'],
                purpose: $purpose
            )
            : ['attempted' => false, 'ok' => false, 'reason' => 'delivery_skipped'];

        Log::info('WHATSAPP_SIM_PIN_SETUP', [
            'user_id' => $user->id,
            'phone' => $user->phone,
            'name' => $user->name,
            'url' => $url,
            'purpose' => $purpose,
            'expires_at' => $token['expires_at']->toDateTimeString(),
            'whatsapp' => $whatsAppDelivery,
        ]);

        return [
            'url' => $url,
            'expires_at' => $token['expires_at'],
            'whatsapp' => $whatsAppDelivery,
        ];
    }

    /**
     * Resolve a valid and active setup token.
     */
    public function resolveActiveToken(string $plainTextToken): ?UserPinSetupToken
    {
        $resolved = $this->resolveTokenStatus($plainTextToken);

        return $resolved['status'] === self::STATUS_ACTIVE
            ? $resolved['token']
            : null;
    }

    /**
     * Resolve token and identify its current status.
     *
     * @return array{token: UserPinSetupToken|null, status: string}
     */
    public function resolveTokenStatus(string $plainTextToken): array
    {
        $token = UserPinSetupToken::query()
            ->with('user')
            ->where('token_hash', hash('sha256', $plainTextToken))
            ->first();

        if (! $token) {
            return [
                'token' => null,
                'status' => self::STATUS_INVALID,
            ];
        }

        if ($token->used_at !== null) {
            return [
                'token' => $token,
                'status' => self::STATUS_USED,
            ];
        }

        if ($token->expires_at->isPast()) {
            return [
                'token' => $token,
                'status' => self::STATUS_EXPIRED,
            ];
        }

        return [
            'token' => $token,
            'status' => self::STATUS_ACTIVE,
        ];
    }

    /**
     * Consume the setup token and persist the new user pin.
     */
    public function consumeToken(UserPinSetupToken $token, string $pin, ?array $legalAcceptance = null): void
    {
        DB::transaction(function () use ($token, $pin, $legalAcceptance) {
            $user = $token->user()->lockForUpdate()->firstOrFail();
            $now = now();

            $user->forceFill([
                'pin' => $pin,
                'pin_set_at' => $now,
                'phone_verified_at' => $user->phone_verified_at ?? $now,
            ])->save();

            $basePhone = $user->clean_phone;
            if ($user->phone === $basePhone || $user->phone === "{$basePhone}-01") {
                User::query()
                    ->where('id', '!=', $user->id)
                    ->where('phone', 'like', "{$basePhone}-%")
                    ->update([
                        'pin' => $user->getRawOriginal('pin'),
                        'pin_set_at' => $now,
                    ]);
            }

            UserPinSetupToken::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => $now]);

            if ($legalAcceptance !== null) {
                $existingAcceptance = UserLegalAcceptance::query()
                    ->where('user_pin_setup_token_id', $token->id)
                    ->exists();

                if (! $existingAcceptance) {
                    UserLegalAcceptance::query()->create([
                        'acceptance_code' => $this->generateLegalAcceptanceCode(),
                        'user_id' => $user->id,
                        'user_pin_setup_token_id' => $token->id,
                        'terms_document_id' => data_get($legalAcceptance, 'terms_document_id'),
                        'privacy_document_id' => data_get($legalAcceptance, 'privacy_document_id'),
                        'terms_version' => (string) data_get($legalAcceptance, 'terms_version', ''),
                        'privacy_version' => (string) data_get($legalAcceptance, 'privacy_version', ''),
                        'accepted_terms' => (bool) data_get($legalAcceptance, 'accepted_terms', false),
                        'accepted_privacy' => (bool) data_get($legalAcceptance, 'accepted_privacy', false),
                        'accepted_sensitive_data' => (bool) data_get($legalAcceptance, 'accepted_sensitive_data', false),
                        'accepted_at' => data_get($legalAcceptance, 'accepted_at', $now),
                        'ip_address' => data_get($legalAcceptance, 'ip_address'),
                        'user_agent' => data_get($legalAcceptance, 'user_agent'),
                    ]);
                }
            }
        });
    }

    /**
     * Create a new setup token and invalidate previous active tokens for the user.
     *
     * @return array{plain_text_token: string, expires_at: Carbon}
     */
    private function createToken(User $user, ?User $createdBy = null): array
    {
        $now = now();
        $expiresAt = $now->copy()->addMinutes(config('auth.pin_setup.ttl', 30));
        $plainTextToken = Str::random(64);

        DB::transaction(function () use ($user, $createdBy, $now, $expiresAt, $plainTextToken) {
            UserPinSetupToken::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => $now]);

            UserPinSetupToken::create([
                'user_id' => $user->id,
                'created_by' => $createdBy?->id,
                'token_hash' => hash('sha256', $plainTextToken),
                'expires_at' => $expiresAt,
            ]);
        });

        return [
            'plain_text_token' => $plainTextToken,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Attempt to deliver setup/reset link via WhatsApp template configured by admins.
     *
     * @return array{attempted: bool, ok: bool, reason?: string, status?: int}
     */
    private function sendWhatsAppTemplate(User $user, string $plainTextToken, string $purpose): array
    {
        $user->loadMissing('policy.plan', 'policy.sales_user');

        $setting = WhatsAppSetting::query()->first();

        if (! $setting || ! filled($setting->access_token) || ! filled($setting->phone_number_id)) {
            return [
                'attempted' => false,
                'ok' => false,
                'reason' => 'missing_api_credentials',
            ];
        }

        $templateName = match ($purpose) {
            self::PURPOSE_SYSTEM_USER_ACTIVATION => $setting->system_user_activation_template_name,
            self::PURPOSE_RESET => $setting->pin_reset_template_name,
            default => $setting->activation_template_name,
        };

        if (! filled($templateName)) {
            return [
                'attempted' => false,
                'ok' => false,
                'reason' => 'missing_template_name',
            ];
        }

        $languageCode = match ($purpose) {
            self::PURPOSE_SYSTEM_USER_ACTIVATION => $setting->system_user_activation_language_code ?: ($setting->default_language ?: 'es_MX'),
            self::PURPOSE_RESET => $setting->pin_reset_language_code ?: ($setting->default_language ?: 'es_MX'),
            default => $setting->activation_language_code ?: ($setting->default_language ?: 'es_MX'),
        };
        $destinations = $this->destinationResolver->resolve(
            phone: $user->clean_phone,
            countryCode: (string) ($user->phone_country_code ?? '52')
        );

        if (empty($destinations)) {
            return [
                'attempted' => false,
                'ok' => false,
                'reason' => 'invalid_phone',
            ];
        }

        $lastResponse = null;
        $policy = $user->policy;
        $parameterContext = [
            'user' => $user,
            'policy' => $policy,
            'sales_user' => $policy?->sales_user,
            'pin_token' => $plainTextToken,
        ];
        $bodyParameters = $this->parameterResolver->resolve(
            match ($purpose) {
                self::PURPOSE_SYSTEM_USER_ACTIVATION => $setting->system_user_activation_body_parameters,
                self::PURPOSE_RESET => $setting->pin_reset_body_parameters,
                default => $setting->activation_body_parameters,
            },
            match ($purpose) {
                self::PURPOSE_SYSTEM_USER_ACTIVATION => WhatsAppTemplateParameterResolver::SYSTEM_USER_ACTIVATION_BODY,
                self::PURPOSE_RESET => WhatsAppTemplateParameterResolver::PIN_RESET_BODY,
                default => WhatsAppTemplateParameterResolver::ACTIVATION_BODY,
            },
            $parameterContext
        );
        $buttonParameters = $this->parameterResolver->resolve(
            match ($purpose) {
                self::PURPOSE_SYSTEM_USER_ACTIVATION => $setting->system_user_activation_button_parameters,
                self::PURPOSE_RESET => $setting->pin_reset_button_parameters,
                default => $setting->activation_button_parameters,
            },
            match ($purpose) {
                self::PURPOSE_SYSTEM_USER_ACTIVATION => WhatsAppTemplateParameterResolver::SYSTEM_USER_ACTIVATION_BUTTON,
                self::PURPOSE_RESET => WhatsAppTemplateParameterResolver::PIN_RESET_BUTTON,
                default => WhatsAppTemplateParameterResolver::ACTIVATION_BUTTON,
            },
            $parameterContext
        );

        foreach ($destinations as $destination) {
            $lastResponse = $this->whatsAppService->sendTemplateMessage(
                setting: $setting,
                to: $destination,
                templateName: $templateName,
                languageCode: $languageCode,
                parameters: $bodyParameters,
                buttonUrlParameters: $buttonParameters
            );

            if ($lastResponse['ok']) {
                return [
                    'attempted' => true,
                    'ok' => true,
                    'status' => $lastResponse['status'],
                    'to' => $destination,
                ];
            }
        }

        return [
            'attempted' => true,
            'ok' => false,
            'status' => $lastResponse['status'] ?? null,
            'reason' => 'all_destinations_failed',
            'tried_to' => $destinations,
        ];
    }

    /**
     * Generate a unique internal legal acceptance code.
     */
    private function generateLegalAcceptanceCode(): string
    {
        do {
            $code = 'LGL-'.strtoupper(Str::random(10));
        } while (UserLegalAcceptance::query()->where('acceptance_code', $code)->exists());

        return $code;
    }
}
