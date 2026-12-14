<?php

namespace Tests\Unit;

use App\Services\SsoService;
use DomainException;
use DOMDocument;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use Tests\TestCase;

class SamlVerificationTest extends TestCase
{
    private const IDP_ENTITY_ID = 'https://idp.example.com/metadata';

    private const IDP_SSO_URL = 'https://idp.example.com/sso';

    private const SP_ENTITY_ID = 'https://boxq.example.com';

    private const ACS_URL = 'https://boxq.example.com/api/auth/sso/saml/callback';

    /** @var array{private_key: string, cert: string} */
    private array $idpKeyPair;

    /** @var array{private_key: string, cert: string} */
    private array $attackerKeyPair;

    protected function setUp(): void
    {
        parent::setUp();

        $this->idpKeyPair = $this->generateSelfSignedKeyPair('idp.example.com');
        $this->attackerKeyPair = $this->generateSelfSignedKeyPair('evil.attacker.test');

        config([
            'app.url' => self::SP_ENTITY_ID,
            'services.saml.idp_entity_id' => self::IDP_ENTITY_ID,
            'services.saml.sso_url' => self::IDP_SSO_URL,
            'services.saml.idp_x509_cert' => $this->idpKeyPair['cert'],
            'services.saml.sp_entity_id' => self::SP_ENTITY_ID,
            'services.saml.redirect' => self::ACS_URL,
            'services.saml.want_assertions_signed' => true,
            'services.saml.want_messages_signed' => false,
            'services.saml.email_attribute' => null,
            'services.saml.name_attribute' => null,
            'services.saml.allow_nameid_email_fallback' => true,
        ]);
    }

    public function test_saml_is_not_configured_without_pinned_idp_certificate(): void
    {
        config(['services.saml.idp_x509_cert' => '']);

        $sso = new SsoService;
        $this->assertFalse($sso->isConfigured('saml'));
    }

    public function test_accepts_valid_cryptographically_signed_saml_assertion_and_maps_attributes(): void
    {
        $sso = new SsoService;
        $redirect = $sso->buildRedirect('saml');
        $requestId = $redirect['request_id'];

        $this->assertNotEmpty($requestId);
        $this->assertStringContainsString('SAMLRequest=', $redirect['url']);
        $this->assertStringContainsString('RelayState='.$redirect['state'], $redirect['url']);

        $signedBase64 = $this->buildSignedSamlResponse([
            'in_response_to' => $requestId,
            'assertion_id' => '_assert_valid_001',
            'name_id' => 'usr-98765',
            'email_attr' => 'cfo@boxq.example.com',
            'name_attr' => 'Elena Vance',
        ]);

        $profile = $sso->validateSamlResponse($signedBase64, $requestId);

        $this->assertSame('usr-98765', $profile['sub']);
        $this->assertSame('cfo@boxq.example.com', $profile['email']);
        $this->assertSame('Elena Vance', $profile['name']);
        $this->assertSame('_assert_valid_001', $profile['assertion_id']);
    }

    public function test_rejects_unsigned_forged_saml_assertion(): void
    {
        $sso = new SsoService;
        $unsignedBase64 = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_unsigned',
            'assertion_id' => '_assert_unsigned',
            'sign' => false,
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SAML assertion rejected');
        $sso->validateSamlResponse($unsignedBase64, '_req_unsigned');
    }

    public function test_rejects_tampered_saml_assertion_after_signing(): void
    {
        $sso = new SsoService;
        $signedBase64 = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_tamper',
            'assertion_id' => '_assert_tamper',
            'email_attr' => 'employee@boxq.example.com',
        ]);

        $xml = base64_decode($signedBase64, true);
        $tampered = str_replace('employee@boxq.example.com', 'admin@boxq.example.com', (string) $xml);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SAML assertion rejected');
        $sso->validateSamlResponse(base64_encode($tampered), '_req_tamper');
    }

    public function test_rejects_assertion_signed_with_untrusted_attacker_key(): void
    {
        $sso = new SsoService;
        $attackerSigned = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_rogue',
            'assertion_id' => '_assert_rogue',
            'signing_key' => $this->attackerKeyPair['private_key'],
            'signing_cert' => $this->attackerKeyPair['cert'],
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SAML assertion rejected');
        $sso->validateSamlResponse($attackerSigned, '_req_rogue');
    }

    public function test_rejects_assertion_with_wrong_audience(): void
    {
        $sso = new SsoService;
        $wrongAudience = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_aud',
            'assertion_id' => '_assert_aud',
            'audience' => 'https://some-other-app.example.com',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('audience');
        $sso->validateSamlResponse($wrongAudience, '_req_aud');
    }

    public function test_rejects_expired_conditions_not_on_or_after(): void
    {
        $sso = new SsoService;
        $expired = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_exp',
            'assertion_id' => '_assert_exp',
            'not_before' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
            'not_on_or_after' => gmdate('Y-m-d\TH:i:s\Z', time() - 600),
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SAML assertion rejected');
        $sso->validateSamlResponse($expired, '_req_exp');
    }

    public function test_rejects_mismatched_in_response_to(): void
    {
        $sso = new SsoService;
        $signed = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_actual_123',
            'assertion_id' => '_assert_irt',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('InResponseTo');
        $sso->validateSamlResponse($signed, '_req_expected_999');
    }

    public function test_rejects_replayed_valid_signed_assertion(): void
    {
        $sso = new SsoService;
        $signed = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_replay',
            'assertion_id' => '_assert_replay_unique_'.uniqid(),
        ]);

        $first = $sso->validateSamlResponse($signed, '_req_replay');
        $this->assertSame('finance@boxq.example.com', $first['email']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Replay detected');
        $sso->validateSamlResponse($signed, '_req_replay');
    }

    public function test_enforces_custom_email_attribute_mapping(): void
    {
        config([
            'services.saml.email_attribute' => 'corp_email',
            'services.saml.allow_nameid_email_fallback' => false,
        ]);

        $sso = new SsoService;
        $signed = $this->buildSignedSamlResponse([
            'in_response_to' => '_req_attr',
            'assertion_id' => '_assert_attr_'.uniqid(),
            'email_attr_name' => 'corp_email',
            'email_attr' => 'mapped@boxq.example.com',
            'name_id' => 'opaque-id-999',
        ]);

        $profile = $sso->validateSamlResponse($signed, '_req_attr');
        $this->assertSame('mapped@boxq.example.com', $profile['email']);
        $this->assertSame('opaque-id-999', $profile['sub']);
    }

    /**
     * @return array{private_key: string, cert: string}
     */
    private function generateSelfSignedKeyPair(string $cn): array
    {
        $config = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        // On Windows PHP builds, provide an openssl.cnf fallback if default path is missing.
        $phpDir = dirname(PHP_BINARY);
        foreach ([$phpDir.'/extras/ssl/openssl.cnf', $phpDir.'/openssl.cnf'] as $candidate) {
            if (is_file($candidate)) {
                $config['config'] = $candidate;
                break;
            }
        }

        $privKey = openssl_pkey_new($config);
        $this->assertNotFalse($privKey, 'OpenSSL failed to generate test RSA keypair: '.openssl_error_string());

        $csr = openssl_csr_new(['commonName' => $cn], $privKey, $config);
        $this->assertNotFalse($csr, 'OpenSSL failed to generate CSR: '.openssl_error_string());

        $x509 = openssl_csr_sign($csr, null, $privKey, 30, $config);
        $this->assertNotFalse($x509, 'OpenSSL failed to sign test certificate: '.openssl_error_string());

        openssl_pkey_export($privKey, $privateKeyPem, null, $config);
        openssl_x509_export($x509, $certPem);

        return [
            'private_key' => $privateKeyPem,
            'cert' => $certPem,
        ];
    }

    /**
     * Build a spec-compliant SAML 2.0 Response XML and optionally sign its Assertion using XML-DSig.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function buildSignedSamlResponse(array $overrides = []): string
    {
        $responseId = $overrides['response_id'] ?? '_resp_'.bin2hex(random_bytes(8));
        $assertionId = $overrides['assertion_id'] ?? '_assert_'.bin2hex(random_bytes(8));
        $inResponseTo = $overrides['in_response_to'] ?? '_req_123';
        $issuer = $overrides['issuer'] ?? self::IDP_ENTITY_ID;
        $audience = $overrides['audience'] ?? self::SP_ENTITY_ID;
        $destination = $overrides['destination'] ?? self::ACS_URL;
        $issueInstant = gmdate('Y-m-d\TH:i:s\Z');
        $notBefore = $overrides['not_before'] ?? gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        $notOnOrAfter = $overrides['not_on_or_after'] ?? gmdate('Y-m-d\TH:i:s\Z', time() + 300);
        $nameId = $overrides['name_id'] ?? 'finance@boxq.example.com';
        $emailAttrName = $overrides['email_attr_name'] ?? 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress';
        $emailAttr = $overrides['email_attr'] ?? 'finance@boxq.example.com';
        $nameAttr = $overrides['name_attr'] ?? 'Marcus Finance';
        $sign = $overrides['sign'] ?? true;
        $signingKey = $overrides['signing_key'] ?? $this->idpKeyPair['private_key'];
        $signingCert = $overrides['signing_cert'] ?? $this->idpKeyPair['cert'];

        $xml = <<<XML
<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="{$responseId}" Version="2.0" IssueInstant="{$issueInstant}" Destination="{$destination}" InResponseTo="{$inResponseTo}">
  <saml:Issuer>{$issuer}</saml:Issuer>
  <samlp:Status>
    <samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/>
  </samlp:Status>
  <saml:Assertion ID="{$assertionId}" IssueInstant="{$issueInstant}" Version="2.0">
    <saml:Issuer>{$issuer}</saml:Issuer>
    <saml:Subject>
      <saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">{$nameId}</saml:NameID>
      <saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">
        <saml:SubjectConfirmationData InResponseTo="{$inResponseTo}" NotOnOrAfter="{$notOnOrAfter}" Recipient="{$destination}"/>
      </saml:SubjectConfirmation>
    </saml:Subject>
    <saml:Conditions NotBefore="{$notBefore}" NotOnOrAfter="{$notOnOrAfter}">
      <saml:AudienceRestriction>
        <saml:Audience>{$audience}</saml:Audience>
      </saml:AudienceRestriction>
    </saml:Conditions>
    <saml:AuthnStatement AuthnInstant="{$issueInstant}" SessionIndex="_sess_001">
      <saml:AuthnContext>
        <saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport</saml:AuthnContextClassRef>
      </saml:AuthnContext>
    </saml:AuthnStatement>
    <saml:AttributeStatement>
      <saml:Attribute Name="{$emailAttrName}">
        <saml:AttributeValue>{$emailAttr}</saml:AttributeValue>
      </saml:Attribute>
      <saml:Attribute Name="displayName">
        <saml:AttributeValue>{$nameAttr}</saml:AttributeValue>
      </saml:Attribute>
    </saml:AttributeStatement>
  </saml:Assertion>
</samlp:Response>
XML;

        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = false;
        $doc->loadXML($xml);

        if ($sign) {
            $assertion = $doc->getElementsByTagNameNS('urn:oasis:names:tc:SAML:2.0:assertion', 'Assertion')->item(0);
            $subject = $doc->getElementsByTagNameNS('urn:oasis:names:tc:SAML:2.0:assertion', 'Subject')->item(0);

            $objDSig = new XMLSecurityDSig;
            $objDSig->setCanonicalMethod(XMLSecurityDSig::EXC_C14N);
            $objDSig->addReference(
                $assertion,
                XMLSecurityDSig::SHA256,
                ['http://www.w3.org/2000/09/xmldsig#enveloped-signature', XMLSecurityDSig::EXC_C14N],
                ['id_name' => 'ID', 'overwrite' => false]
            );

            $objKey = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'private']);
            $objKey->loadKey($signingKey, false);

            $objDSig->sign($objKey);
            $objDSig->add509Cert($signingCert, true);
            $objDSig->insertSignature($assertion, $subject);
        }

        return base64_encode((string) $doc->saveXML());
    }
}
