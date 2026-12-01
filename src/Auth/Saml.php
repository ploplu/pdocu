<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use OneLogin\Saml2\Auth as SamlAuth;
use Pdocu\Util\AtomicFile;

/**
 * SAML 2.0 sign-in (onelogin/php-saml): AD FS, Entra ID, Okta, Shibboleth, Keycloak …
 * pdocu is the service provider: metadata at /saml/metadata, assertion consumer at /saml/acs.
 * Signed assertions are required; every response must answer a request pdocu sent (kept for
 * 10 minutes in data/auth/saml-requests.json), so responses cannot be replayed.
 *
 * Config "saml": enabled, label, idp_entity_id, idp_sso_url, idp_cert, username_attr,
 * groups_attr, strip_domain.
 */
final class Saml
{
    public function __construct(private readonly array $config, private readonly string $requestsFile)
    {
    }

    public function enabled(): bool
    {
        return !empty($this->config['enabled']) && ($this->config['idp_sso_url'] ?? '') !== '' && ($this->config['idp_cert'] ?? '') !== ''
            && class_exists(SamlAuth::class);
    }

    public function label(): string
    {
        $l = trim((string)($this->config['label'] ?? ''));
        return $l !== '' ? $l : 'SAML';
    }

    public function settings(string $baseUrl): array
    {
        return [
            'strict' => true,
            'debug' => false,
            'baseurl' => $baseUrl . '/saml',
            'sp' => [
                'entityId' => $baseUrl . '/saml/metadata',
                'assertionConsumerService' => ['url' => $baseUrl . '/saml/acs', 'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST'],
                'NameIDFormat' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
            ],
            'idp' => [
                'entityId' => (string)($this->config['idp_entity_id'] ?? ''),
                'singleSignOnService' => ['url' => (string)($this->config['idp_sso_url'] ?? ''), 'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect'],
                'x509cert' => self::cleanCert((string)($this->config['idp_cert'] ?? '')),
            ],
            'security' => [
                'wantAssertionsSigned' => true,
                'wantMessagesSigned' => false,
                'requestedAuthnContext' => false,
                'wantNameId' => false,
                'rejectUnsolicitedResponsesWithInResponseTo' => true,
                'relaxDestinationValidation' => false,
            ],
        ];
    }

    /** Certificate as one base64 line (PEM headers and white space removed). */
    public static function cleanCert(string $cert): string
    {
        $cert = preg_replace('/-----(BEGIN|END) CERTIFICATE-----/', '', $cert) ?? '';
        return preg_replace('/[^A-Za-z0-9+\/=]/', '', $cert) ?? '';
    }

    /** URL of the identity provider with a new authentication request. */
    public function loginUrl(string $baseUrl, string $relayState): string
    {
        $auth = new SamlAuth($this->settings($baseUrl));
        $url = (string)$auth->login($relayState, [], false, false, true);
        $this->remember((string)$auth->getLastRequestID());
        return $url;
    }

    public function metadata(string $baseUrl): string
    {
        $settings = new \OneLogin\Saml2\Settings($this->settings($baseUrl), true);
        return $settings->getSPMetadata();
    }

    /**
     * Validates the posted SAMLResponse.
     * @return array{name:string,display:string,email:string,groups:list<string>}
     */
    public function finish(string $baseUrl): array
    {
        $auth = new SamlAuth($this->settings($baseUrl));
        $inResponseTo = self::inResponseTo((string)($_POST['SAMLResponse'] ?? ''));
        if ($inResponseTo === null || !$this->consume($inResponseTo)) {
            throw new \RuntimeException('Unknown or expired sign-in request — please start again.');
        }
        $auth->processResponse($inResponseTo);
        if ($auth->getErrors() !== [] || !$auth->isAuthenticated()) {
            throw new \RuntimeException('SAML response rejected: ' . ($auth->getLastErrorReason() ?: implode(', ', $auth->getErrors())));
        }
        $attrs = $auth->getAttributes();
        $first = static fn(string $k) => isset($attrs[$k]) ? (string)(is_array($attrs[$k]) ? ($attrs[$k][0] ?? '') : $attrs[$k]) : '';
        $userAttr = trim((string)($this->config['username_attr'] ?? ''));
        $name = $userAttr !== '' ? $first($userAttr) : '';
        if ($name === '') {
            $name = (string)$auth->getNameId();
        }
        if (($this->config['strip_domain'] ?? true) && str_contains($name, '@')) {
            $name = strstr($name, '@', true);
        }
        if (str_contains($name, '\\')) {
            $name = substr($name, strrpos($name, '\\') + 1);
        }
        $groupsAttr = trim((string)($this->config['groups_attr'] ?? '')) ?: 'http://schemas.microsoft.com/ws/2008/06/identity/claims/groups';
        $groups = array_values(array_filter(array_map('strval', (array)($attrs[$groupsAttr] ?? $attrs['groups'] ?? [])), 'strlen'));
        return [
            'name' => $name,
            'display' => $first('http://schemas.microsoft.com/identity/claims/displayname') ?: $first('displayName') ?: $first('name'),
            'email' => $first('http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress') ?: $first('email') ?: $first('mail'),
            'groups' => array_slice($groups, 0, 500),
        ];
    }

    private static function inResponseTo(string $b64): ?string
    {
        $xml = base64_decode($b64, true);
        if ($xml === false || $xml === '') {
            return null;
        }
        $doc = \Pdocu\Util\Xml::load($xml);
        $id = $doc?->documentElement?->getAttribute('InResponseTo') ?? '';
        return preg_match('/^[A-Za-z0-9_.-]{10,100}$/', $id) ? $id : null;
    }

    private function remember(string $id): void
    {
        AtomicFile::ensureDir(dirname($this->requestsFile));
        AtomicFile::update($this->requestsFile, static function (?string $raw) use ($id) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? array_filter($d, static fn($t) => (int)$t > time() - 600) : [];
            $d[$id] = time();
            return (string)json_encode($d);
        });
    }

    private function consume(string $id): bool
    {
        $found = false;
        AtomicFile::update($this->requestsFile, static function (?string $raw) use ($id, &$found) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? array_filter($d, static fn($t) => (int)$t > time() - 600) : [];
            $found = isset($d[$id]);
            unset($d[$id]);
            return (string)json_encode($d);
        });
        return $found;
    }
}
