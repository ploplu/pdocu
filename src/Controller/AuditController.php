<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Pdocu\Util\AuditLog;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Audit log viewer: site admins see their site's entries (This site → Audit log), superadmins
 * every entry (General → Audit log). Filter by user, event, date and text; export as CSV.
 */
final class AuditController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly View $view,
        private readonly Translator $t,
        private readonly AuditLog $log,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function filter(ServerRequestInterface $req, bool $all): array
    {
        $q = $req->getQueryParams();
        $s = static fn(string $k, int $max = 100): string => is_string($q[$k] ?? null) ? mb_substr(trim($q[$k]), 0, $max) : '';
        $date = static fn(string $v): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
        return [
            'site' => $all ? (($s('site') !== '') ? $s('site') : null) : $this->ctx->site()->id,
            'user' => $s('user'),
            'event' => $s('event'),
            'from' => $date($s('from')),
            'to' => $date($s('to')),
            'text' => $s('text'),
        ];
    }

    /** GET /admin/audit (this site) */
    public function site(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->user($req)->hasRole('admin')) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
        return $this->render($req, $res, false);
    }

    /** GET /admin/audit/all (whole installation, superadmins) */
    public function all(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->user($req)->isSuperadmin()) {
            $this->deny($req, $this->t->t('err_superadmin_only'));
        }
        return $this->render($req, $res, true);
    }

    private function render(ServerRequestInterface $req, ResponseInterface $res, bool $all): ResponseInterface
    {
        $f = $this->filter($req, $all);
        $csv = ($req->getQueryParams()['format'] ?? '') === 'csv';
        $entries = $this->log->query($f, $csv ? 100000 : 500);
        if ($csv) {
            $this->audit($req, 'audit.export', ['rows' => count($entries)]);
            return $this->csv($res, $entries);
        }
        return $this->view->render($req, $res, 'admin/audit.twig', [
            'entries' => $entries,
            'f' => $f,
            'all' => $all,
            'events' => $this->log->eventNames(),
            'sites' => $all ? $this->ctx->registry()->all() : [],
            'query' => http_build_query(array_filter($req->getQueryParams(), static fn($v, $k) => is_string($v) && $k !== 'format', ARRAY_FILTER_USE_BOTH)),
            'no_site' => $all,
        ]);
    }

    /** @param list<array<string,mixed>> $entries */
    private function csv(ResponseInterface $res, array $entries): ResponseInterface
    {
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, "\xEF\xBB\xBF");               // UTF-8 BOM for Excel
        fputcsv($fh, ['time', 'event', 'user', 'site', 'ip', 'details'], ';');
        foreach ($entries as $e) {
            $details = array_diff_key($e, array_flip(['t', 'event', 'user', 'site', 'ip']));
            $row = [(string)($e['t'] ?? ''), (string)($e['event'] ?? ''), (string)($e['user'] ?? ''), (string)($e['site'] ?? ''),
                (string)($e['ip'] ?? ''), $details === [] ? '' : (string)json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
            // no spreadsheet formulas from log values
            $row = array_map(static fn(string $v) => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $row);
            fputcsv($fh, $row, ';');
        }
        rewind($fh);
        $res->getBody()->write((string)stream_get_contents($fh));
        fclose($fh);
        return $res->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="pdocu-audit-' . date('Ymd-His') . '.csv"');
    }
}
