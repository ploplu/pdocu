<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Pdocu\Site\SiteRegistry;

/**
 * MFA policy for form sign-ins (local accounts and AD username/password):
 *   off       no second factor, even for people who set one up
 *   optional  everyone may turn it on in "My account"
 *   admins    required for administrators (of any site or globally); optional for everyone else
 *   all       required for every form sign-in
 * Windows / web server sign-in is never asked: the directory secures it.
 */
final class Mfa
{
    public const MODES = ['off', 'optional', 'admins', 'all'];

    public function __construct(
        private readonly MfaStore $store,
        private readonly RoleResolver $roles,
        private readonly SiteRegistry $sites,
        private readonly array $config,
    ) {
    }

    public function mode(): string
    {
        $m = (string)($this->config['mfa']['mode'] ?? 'optional');
        return in_array($m, self::MODES, true) ? $m : 'optional';
    }

    public function enabled(): bool
    {
        return $this->mode() !== 'off';
    }

    /** "local" / "ad" for people who signed in with the form, else null (Windows, web server, guests). */
    public static function kindOf(User $user): ?string
    {
        if ($user->isLocal()) {
            return 'local';
        }
        if ($user->source === 'session' && ($_SESSION['pdocu_auth'] ?? '') === 'ad') {
            return 'ad';
        }
        return null;
    }

    public function keyOf(User $user): ?string
    {
        $kind = self::kindOf($user);
        return $kind !== null ? MfaStore::key($kind, $user->name) : null;
    }

    public function isEnrolled(User $user): bool
    {
        $k = $this->keyOf($user);
        return $k !== null && $this->store->isEnrolled($k);
    }

    public function requiredFor(User $user): bool
    {
        return match ($this->mode()) {
            'all' => true,
            'admins' => $this->isAdminAnywhere($user),
            default => false,
        };
    }

    /** Superadmin, or admin of at least one site. */
    public function isAdminAnywhere(User $user): bool
    {
        if ($this->roles->isSuperadmin($user)) {
            return true;
        }
        foreach ($this->sites->all() as $site) {
            if ($this->roles->roleFor($user, $site) === Role::ADMIN) {
                return true;
            }
        }
        return false;
    }

    public function issuer(string $appName): string
    {
        $i = trim((string)($this->config['mfa']['issuer'] ?? ''));
        return str_replace(':', '', $i !== '' ? $i : $appName);
    }

    /** QR code of an otpauth:// URI as data: URL (SVG, no GD needed). */
    public static function qrDataUri(string $text): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 2), new SvgImageBackEnd()));
        return 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($text));
    }
}
