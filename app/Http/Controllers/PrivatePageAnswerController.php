<?php

namespace App\Http\Controllers;

use App\Support\PrivatePages;
use App\Support\Stealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Answers left on a private page (docs/PRIVATE-PAGES.md § Answers): a reviewer picks a choice / writes a note per
 * question id, the page POSTs it here and the server appends one JSON line to `private_pages.answers_file`
 * (append-only; nothing is ever rewritten). Same gate as the pages (route group `stealth:pages`, StealthRoutes 404s
 * anonymous requests first) PLUS Stealth::gated() here, so answers stay private even if PRIVATE_PAGES_MODE=on.
 *
 *   GET  /{path}/answers.json[?page=slug]  → {csrf, answers: {question_id: {choice, note, ts}}, count}
 *   POST /{path}/answers  JSON {page?, answers: [{question_id, choice?, note?}, …]}  (or one answer at top level)
 *
 * CSRF: the Laravel token (from answers.json) in X-CSRF-TOKEN (web group), plus a custom header (X-Private-Answer: 1),
 * a JSON body and a same-origin Origin / Sec-Fetch-Site check. Limits: body ≤ 64 KB, ≤ 80 answers per request,
 * choice ≤ 300 chars, note ≤ 8,000 chars, file ≤ 5 MB, route throttle. Text that looks like key material (PEM block,
 * 64-hex or 86–90-char base58 token, JSON byte array) is refused: the page must never collect secrets.
 */
class PrivatePageAnswerController extends Controller
{
    public const ID_RE = '/^[a-z0-9][a-z0-9_.-]{0,63}$/';

    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'X-Content-Type-Options' => 'nosniff',
    ];

    private const MAX_BODY = 65536;

    private const MAX_ITEMS = 80;

    private const MAX_CHOICE = 300;

    private const MAX_NOTE = 8000;

    private const MAX_FILE = 5 * 1024 * 1024;

    public static function file(): string
    {
        return (string) config('private_pages.answers_file', storage_path('app/hq/answers.jsonl'));
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(Stealth::gated($request), 404);
        $page = $this->page($request->query('page'));
        $latest = [];
        $count = 0;
        foreach ($this->rows() as $row) {
            if ($page !== '' && ($row['page'] ?? '') !== '' && $row['page'] !== $page) {
                continue;
            }
            $count++;
            $latest[$row['question_id']] = ['choice' => $row['choice'] ?? '', 'note' => $row['note'] ?? '', 'ts' => $row['ts'] ?? ''];
        }

        return response()->json(['csrf' => csrf_token(), 'page' => $page, 'answers' => (object) $latest, 'count' => $count], 200, self::HEADERS);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(Stealth::gated($request), 404);
        if ($request->header('X-Private-Answer') !== '1' || ! $request->isJson() || ! $this->sameOrigin($request)) {
            return $this->fail(403, 'bad request origin');
        }
        $raw = (string) $request->getContent();
        if (strlen($raw) > self::MAX_BODY) {
            return $this->fail(413, 'too large');
        }
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return $this->fail(422, 'invalid JSON');
        }
        $items = isset($data['answers']) ? $data['answers'] : [$data];
        if (! is_array($items) || ! array_is_list($items) || count($items) < 1 || count($items) > self::MAX_ITEMS) {
            return $this->fail(422, 'answers must be a list of 1–'.self::MAX_ITEMS);
        }
        $page = $this->page($data['page'] ?? '');

        $rows = [];
        $errors = [];
        foreach ($items as $i => $it) {
            $err = $this->invalid($it);
            if ($err !== null) {
                $errors[] = ['index' => $i, 'question_id' => is_array($it) ? (string) ($it['question_id'] ?? '') : '', 'error' => $err];

                continue;
            }
            $rows[] = $it;
        }
        if ($errors) {
            return response()->json(['ok' => false, 'errors' => $errors], 422, self::HEADERS);
        }

        $file = self::file();
        if (is_file($file) && filesize($file) > self::MAX_FILE) {
            return $this->fail(507, 'answers file full');
        }
        $ts = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $ipHash = substr(hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 0, 16);
        $ua = $this->shortUa((string) $request->userAgent());
        $cookie = Stealth::cookiePayload($request);
        $via = $cookie ? ($cookie['k'] === 'a' ? 'admin-cookie' : 'stealth-cookie') : 'admin-session';
        $lines = '';
        $saved = [];
        foreach ($rows as $it) {
            $row = [
                'question_id' => $it['question_id'],
                'choice' => $this->clean($it['choice'] ?? ''),
                'note' => $this->clean($it['note'] ?? '', true),
                'ts' => $ts,
                'page' => $page,
                'ip_hash' => $ipHash,
                'ua' => $ua,
                'via' => $via,
            ];
            $lines .= json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            $saved[$row['question_id']] = ['choice' => $row['choice'], 'note' => $row['note'], 'ts' => $ts];
        }
        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            return $this->fail(500, 'storage not writable');
        }
        if (@file_put_contents($file, $lines, FILE_APPEND | LOCK_EX) === false) {
            return $this->fail(500, 'storage not writable');
        }
        @chmod($file, 0640);

        return response()->json(['ok' => true, 'saved' => (object) $saved, 'ts' => $ts], 200, self::HEADERS);
    }

    /** null = valid, else a short reason. */
    private function invalid($it): ?string
    {
        if (! is_array($it)) {
            return 'not an object';
        }
        $id = $it['question_id'] ?? null;
        if (! is_string($id) || ! preg_match(self::ID_RE, $id)) {
            return 'question_id';
        }
        foreach (['choice' => self::MAX_CHOICE, 'note' => self::MAX_NOTE] as $k => $max) {
            $v = $it[$k] ?? '';
            if ($v !== null && ! is_string($v)) {
                return $k.' must be text';
            }
            if (mb_strlen((string) $v) > $max) {
                return $k.' too long (max '.$max.')';
            }
            if (! mb_check_encoding((string) $v, 'UTF-8')) {
                return $k.' encoding';
            }
            if (self::looksSecret((string) $v)) {
                return 'looks like a private key, seed or signature: never paste secrets here';
            }
        }
        if (trim((string) ($it['choice'] ?? '')) === '' && trim((string) ($it['note'] ?? '')) === '') {
            return 'empty answer';
        }

        return null;
    }

    public static function looksSecret(string $s): bool
    {
        return (bool) (preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $s)
            || preg_match('/(?<![0-9a-fA-F])[0-9a-fA-F]{64}(?![0-9a-fA-F])/', $s)         // 32-byte hex key (Flow/EVM, 0x-prefixed too)
            || preg_match('/(?<![1-9A-HJ-NP-Za-km-z])[1-9A-HJ-NP-Za-km-z]{86,90}(?![1-9A-HJ-NP-Za-km-z])/', $s) // Solana secret key
            || preg_match('/\[\s*\d{1,3}(\s*,\s*\d{1,3}){31,}\s*\]/', $s));                  // keypair JSON byte array
    }

    private function sameOrigin(Request $request): bool
    {
        $site = strtolower((string) $request->headers->get('Sec-Fetch-Site', ''));
        if ($site !== '' && $site !== 'same-origin') {
            return false;
        }
        $origin = (string) $request->headers->get('Origin', '');
        if ($origin === '') {
            return true; // same-origin fetches may omit Origin on some browsers; the custom header still forces CORS
        }
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) && strcasecmp($host, $request->getHost()) === 0;
    }

    private function page($v): string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';

        return preg_match('/^'.PrivatePages::SLUG_RE.'$/', $v) ? $v : '';
    }

    private function clean(?string $s, bool $multiline = false): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", (string) $s);
        $s = preg_replace($multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $s) ?? '';

        return trim($s);
    }

    private function shortUa(string $ua): string
    {
        $b = preg_match('/(Firefox|Edg|Chrome|Safari)\/[\d.]+/', $ua, $m) ? $m[0] : 'other';
        $os = preg_match('/(iPhone|iPad|Android|Mac OS X|Windows|Linux)/', $ua, $m2) ? $m2[1] : '';

        return substr(trim($b.' '.$os), 0, 60);
    }

    /** All stored rows (bad lines skipped). */
    private function rows(): array
    {
        $file = self::file();
        if (! is_file($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && is_string($row['question_id'] ?? null)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private function fail(int $status, string $error): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $error], $status, self::HEADERS);
    }
}
