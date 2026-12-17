<?php

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OneLogin\Saml2\AuthnRequest;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\Response as SamlResponse;
use OneLogin\Saml2\Settings as SamlSettings;
use OneLogin\Saml2\Utils as SamlUtils;
use Throwable;

class SsoService
{
    public const PROVIDERS = ['google', 'microsoft', 'saml'];

    private const DEFAULT_SAML_EMAIL_ATTRIBUTES = [
        'email',
        'mail',
        'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
        'urn:oid:0.9.2342.19200300.100.1.3',
    ];

    private const DEFAULT_SAML_NAME_ATTRIBUTES = [
        'displayName',
        'name',
        'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
        'cn',
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function providers(): array
    {
        return [
            [
                'id' => 'google',
                'name' => 'Google Workspace',
                'configured' => filled(config('services.google.client_id')) && filled(config('services.google.client_secret')),
                'redirect_endpoint' => '/api/auth/sso/google/redirect',
            ],
            [
                'id' => 'microsoft',
                'name' => 'Microsoft Entra ID',
                'configured' => filled(config('services.microsoft.client_id')) && filled(config('services.microsoft.client_secret')),
                'redirect_endpoint' => '/api/auth/sso/microsoft/redirect',
            ],
            [
                'id' => 'saml',
                'name' => 'Enterprise SAML 2.0',
                'configured' => filled(config('services.saml.idp_entity_id'))
                    && filled(config('services.saml.sso_url'))
                    && filled(config('services.saml.idp_x509_cert')),
                'redirect_endpoint' => '/api/auth/sso/saml/redirect',
            ],
        ];
    }

    public function isConfigured(string $provider): bool
    {
        foreach ($this->providers() as $item) {
            if ($item['id'] === $provider) {
                return (bool) $item['configured'];
            }
        }

        return false;
    }

    /**
     * Build a CSRF-protected authorization redirect URL for Google, Microsoft, or SAML.
     *
     * @return array{provider: string, state: string, url: string, request_id?: string}
     */
    public function buildRedirect(string $provider): array
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new DomainException("Unsupported SSO provider: {$provider}.");
        }

        if (! $this->isConfigured($provider)) {
            throw new DomainException("SSO provider '{$provider}' is not configured on this server.");
        }

        $state = Str::random(40);
        $callbackUrl = $this->callbackUrl($provider);
        $requestId = null;

        if ($provider === 'saml') {
            $settings = $this->buildSamlSettings();
            $authnRequest = new AuthnRequest($settings);
            $requestId = $authnRequest->getId();
            $encodedRequest = $authnRequest->getRequest();

            $ssoUrl = (string) config('services.saml.sso_url');
            $separator = str_contains($ssoUrl, '?') ? '&' : '?';
            $url = $ssoUrl.$separator.http_build_query([
                'SAMLRequest' => $encodedRequest,
                'RelayState' => $state,
            ]);
        } elseif ($provider === 'google') {
            $url = 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
                'client_id' => config('services.google.client_id'),
                'redirect_uri' => $callbackUrl,
                'response_type' => 'code',
                'scope' => 'openid email profile',
                'state' => $state,
                'access_type' => 'online',
                'prompt' => 'select_account',
            ]);
        } else {
            $url = sprintf(
                'https://login.microsoftonline.com/%s/oauth2/v2.0/authorize?%s',
                rawurlencode((string) config('services.microsoft.tenant', 'common')),
                http_build_query([
                    'client_id' => config('services.microsoft.client_id'),
                    'redirect_uri' => $callbackUrl,
                    'response_type' => 'code',
                    'scope' => 'openid email profile User.Read',
                    'state' => $state,
                ])
            );
        }

        Cache::put("boxq:sso:state:{$state}", [
            'provider' => $provider,
            'request_id' => $requestId,
            'issued_at' => now()->timestamp,
        ], now()->addMinutes(10));

        $result = [
            'provider' => $provider,
            'state' => $state,
            'url' => $url,
        ];

        if ($requestId !== null) {
            $result['request_id'] = $requestId;
        }

        return $result;
    }

    /**
     * Validate state, exchange authorization code (or cryptographically verify SAML assertion), and resolve the BoxQ User.
     *
     * @param  array<string, mixed>  $payload
     * @return array{user: User, profile: array<string, mixed>}
     */
    public function authenticateCallback(string $provider, array $payload): array
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new DomainException("Unsupported SSO provider: {$provider}.");
        }

        if (! $this->isConfigured($provider)) {
            throw new DomainException("SSO provider '{$provider}' is not configured on this server.");
        }

        $state = (string) ($payload['state'] ?? $payload['RelayState'] ?? '');
        $cached = $state !== '' ? Cache::pull("boxq:sso:state:{$state}") : null;

        if (! is_array($cached) || ($cached['provider'] ?? null) !== $provider) {
            throw new DomainException('Invalid or expired SSO state parameter.');
        }

        $profile = match ($provider) {
            'google' => $this->exchangeGoogleCode((string) ($payload['code'] ?? '')),
            'microsoft' => $this->exchangeMicrosoftCode((string) ($payload['code'] ?? '')),
            'saml' => $this->validateSamlResponse(
                (string) ($payload['SAMLResponse'] ?? ''),
                isset($cached['request_id']) ? (string) $cached['request_id'] : null
            ),
        };

        $email = strtolower(trim((string) ($profile['email'] ?? '')));
        $subject = (string) ($profile['sub'] ?? '');

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('SSO identity provider did not return a valid email address.');
        }

        $user = null;
        if ($subject !== '') {
            $user = User::query()
                ->where('sso_provider', $provider)
                ->where('sso_subject_id', $subject)
                ->first();
        }

        if (! $user) {
            $user = User::query()->where('email', $email)->first();
        }

        if (! $user) {
            throw new DomainException('No BoxQ account found for '.$email.'. Please ask your administrator to provision access.');
        }

        if (! $user->isActive()) {
            throw new DomainException('This account has been deactivated.');
        }

        $user->forceFill([
            'sso_provider' => $provider,
            'sso_subject_id' => $subject !== '' ? $subject : $user->sso_subject_id,
            'last_login_at' => now(),
        ])->save();

        return [
            'user' => $user,
            'profile' => $profile,
        ];
    }

    /**
     * Cryptographically verify a SAML 2.0 Response using onelogin/php-saml + xmlseclibs:
     * - XML schema & anti-XSW single-assertion validation
     * - XML-DSig signature verification against pinned IdP X.509 certificate
     * - InResponseTo binding to the SP-initiated AuthnRequest ID
     * - Destination & SubjectConfirmationData Recipient matching ACS URL
     * - Issuer matching configured IdP Entity ID
     * - Mandatory AudienceRestriction matching SP Entity ID
     * - Mandatory Conditions NotBefore / NotOnOrAfter expiration checks
     * - Atomic one-time assertion ID replay protection
     * - Explicit AttributeStatement mapping (with validated NameID email fallback)
     *
     * @return array{sub: string, email: string, name: string, assertion_id: string, attributes: array<string, mixed>}
     */
    public function validateSamlResponse(string $samlResponseBase64, ?string $expectedRequestId = null): array
    {
        if (trim($samlResponseBase64) === '') {
            throw new DomainException('Missing SAMLResponse assertion.');
        }

        if (! $this->isConfigured('saml')) {
            throw new DomainException('SAML 2.0 is not fully configured (IdP Entity ID, SSO URL, and IdP X.509 certificate are required).');
        }

        $settings = $this->buildSamlSettings();
        $spEntityId = (string) $settings->getSPData()['entityId'];
        $acsUrl = $this->callbackUrl('saml');

        // Align OneLogin\Saml2\Utils with the configured ACS URL so Destination & Recipient checks
        // work consistently behind reverse proxies, load balancers, and test harnesses.
        $parsedAcs = parse_url($acsUrl);
        $acsOrigin = ($parsedAcs['scheme'] ?? 'https').'://'.($parsedAcs['host'] ?? 'localhost')
            .(isset($parsedAcs['port']) ? ':'.$parsedAcs['port'] : '');
        $acsPath = $parsedAcs['path'] ?? '/api/auth/sso/saml/callback';

        $prevRequestUri = $_SERVER['REQUEST_URI'] ?? null;
        $prevQueryString = $_SERVER['QUERY_STRING'] ?? null;

        try {
            SamlUtils::setBaseURL($acsOrigin);
            $_SERVER['REQUEST_URI'] = $acsPath;
            $_SERVER['QUERY_STRING'] = '';

            $response = new SamlResponse($settings, $samlResponseBase64);

            if (! $response->isValid($expectedRequestId)) {
                $reason = $response->getError() ?: 'Invalid SAML signature or assertion.';
                throw new DomainException('SAML assertion rejected: '.$reason);
            }

            // Enforce mandatory AudienceRestriction matching SP Entity ID (even if omitted in XML).
            $audiences = $response->getAudiences();
            if ($audiences === [] || ! in_array($spEntityId, $audiences, true)) {
                throw new DomainException('SAML assertion rejected: Missing or mismatched AudienceRestriction for SP.');
            }

            // Enforce mandatory Conditions/@NotOnOrAfter so non-expiring assertions are never accepted.
            $notOnOrAfter = $response->getAssertionNotOnOrAfter();
            if ($notOnOrAfter === null) {
                throw new DomainException('SAML assertion rejected: Assertion is missing Conditions/@NotOnOrAfter expiration.');
            }

            // Enforce one-time assertion replay protection until assertion expiration (min 10 minutes).
            $assertionId = trim((string) $response->getAssertionId());
            if ($assertionId === '') {
                throw new DomainException('SAML assertion rejected: Missing Assertion ID.');
            }

            $replayTtlSeconds = max(600, ($notOnOrAfter - time()) + Constants::ALLOWED_CLOCK_DRIFT);
            $replayKey = 'boxq:saml:replay:'.hash('sha256', $assertionId);
            if (! Cache::add($replayKey, 1, now()->addSeconds($replayTtlSeconds))) {
                throw new DomainException('SAML assertion rejected: Replay detected (assertion already consumed).');
            }

            $attributes = array_merge(
                $response->getAttributesWithFriendlyName(),
                $response->getAttributes()
            );

            $nameId = trim((string) $response->getNameId());
            $email = $this->extractSamlEmail($attributes, $nameId);

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new DomainException('SAML assertion rejected: No valid email attribute or NameID found.');
            }

            $displayName = $this->extractSamlAttribute(
                $attributes,
                $this->configuredAttributeList('services.saml.name_attribute', self::DEFAULT_SAML_NAME_ATTRIBUTES)
            ) ?: $email;

            return [
                'sub' => $nameId !== '' ? $nameId : $email,
                'email' => strtolower($email),
                'name' => $displayName,
                'assertion_id' => $assertionId,
                'attributes' => $attributes,
            ];
        } catch (DomainException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DomainException('SAML assertion rejected: '.$e->getMessage(), 0, $e);
        } finally {
            SamlUtils::setBaseURL('');
            if ($prevRequestUri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $prevRequestUri;
            }
            if ($prevQueryString === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $prevQueryString;
            }
        }
    }

    private function buildSamlSettings(): SamlSettings
    {
        $spEntityId = (string) (config('services.saml.sp_entity_id') ?: config('app.url'));
        $acsUrl = $this->callbackUrl('saml');

        return new SamlSettings([
            'strict' => true,
            'debug' => false,
            'sp' => [
                'entityId' => $spEntityId,
                'assertionConsumerService' => [
                    'url' => $acsUrl,
                    'binding' => Constants::BINDING_HTTP_POST,
                ],
                'NameIDFormat' => Constants::NAMEID_EMAIL_ADDRESS,
            ],
            'idp' => [
                'entityId' => (string) config('services.saml.idp_entity_id'),
                'singleSignOnService' => [
                    'url' => (string) config('services.saml.sso_url'),
                    'binding' => Constants::BINDING_HTTP_REDIRECT,
                ],
                'x509cert' => (string) config('services.saml.idp_x509_cert'),
            ],
            'security' => [
                'wantAssertionsSigned' => (bool) config('services.saml.want_assertions_signed', true),
                'wantMessagesSigned' => (bool) config('services.saml.want_messages_signed', false),
                'wantXMLValidation' => true,
                'wantNameId' => true,
                'rejectUnsolicitedResponsesWithInResponseTo' => true,
                'relaxDestinationValidation' => false,
            ],
        ], true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function extractSamlEmail(array $attributes, string $nameId): string
    {
        $emailKeys = $this->configuredAttributeList('services.saml.email_attribute', self::DEFAULT_SAML_EMAIL_ATTRIBUTES);
        $fromAttr = $this->extractSamlAttribute($attributes, $emailKeys);

        if ($fromAttr !== '') {
            return $fromAttr;
        }

        if ((bool) config('services.saml.allow_nameid_email_fallback', true) && filter_var($nameId, FILTER_VALIDATE_EMAIL)) {
            return $nameId;
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, string>  $keys
     */
    private function extractSamlAttribute(array $attributes, array $keys): string
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }
            $value = $attributes[$key];
            if (is_array($value)) {
                $first = reset($value);
                if (is_string($first) && trim($first) !== '') {
                    return trim($first);
                }
            } elseif (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * @param  array<int, string>  $defaults
     * @return array<int, string>
     */
    private function configuredAttributeList(string $configKey, array $defaults): array
    {
        $configured = config($configKey);
        if (is_string($configured) && trim($configured) !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $configured))));
        }

        return $defaults;
    }

    /**
     * @return array{sub: string, email: string, name: string}
     */
    private function exchangeGoogleCode(string $code): array
    {
        if ($code === '') {
            throw new DomainException('Missing authorization code from Google.');
        }

        $tokenRes = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->callbackUrl('google'),
        ]);

        if (! $tokenRes->successful() || ! $tokenRes->json('access_token')) {
            throw new DomainException('Google token exchange failed.');
        }

        $userRes = Http::withToken((string) $tokenRes->json('access_token'))
            ->timeout(15)
            ->get('https://openidconnect.googleapis.com/v1/userinfo');

        if (! $userRes->successful()) {
            throw new DomainException('Failed to fetch Google user profile.');
        }

        if ($userRes->json('email_verified') !== true) {
            throw new DomainException('Google account email is not verified.');
        }

        return [
            'sub' => (string) ($userRes->json('sub') ?? ''),
            'email' => (string) ($userRes->json('email') ?? ''),
            'name' => (string) ($userRes->json('name') ?? ''),
        ];
    }

    /**
     * @return array{sub: string, email: string, name: string}
     */
    private function exchangeMicrosoftCode(string $code): array
    {
        if ($code === '') {
            throw new DomainException('Missing authorization code from Microsoft.');
        }

        $tenant = (string) config('services.microsoft.tenant', 'common');
        $tokenRes = Http::asForm()->timeout(15)->post(
            "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token",
            [
                'client_id' => config('services.microsoft.client_id'),
                'client_secret' => config('services.microsoft.client_secret'),
                'code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => $this->callbackUrl('microsoft'),
                'scope' => 'openid email profile User.Read',
            ]
        );

        if (! $tokenRes->successful() || ! $tokenRes->json('access_token')) {
            throw new DomainException('Microsoft token exchange failed.');
        }

        $userRes = Http::withToken((string) $tokenRes->json('access_token'))
            ->timeout(15)
            ->get('https://graph.microsoft.com/v1.0/me');

        if (! $userRes->successful()) {
            throw new DomainException('Failed to fetch Microsoft Entra ID profile.');
        }

        return [
            'sub' => (string) ($userRes->json('id') ?? ''),
            'email' => (string) ($userRes->json('mail') ?: $userRes->json('userPrincipalName') ?: ''),
            'name' => (string) ($userRes->json('displayName') ?? ''),
        ];
    }

    private function callbackUrl(string $provider): string
    {
        $configured = config("services.{$provider}.redirect");
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return rtrim((string) config('app.url'), '/')."/api/auth/sso/{$provider}/callback";
    }
}
