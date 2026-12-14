<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Billing → Broadcast: the open billings of every client business + SMS reminders through Brevo.
 *   GET    /api/broadcast/billings?q=&only_open=1   one row per business: balance, periods, mobile numbers, last SMS
 *   GET    /api/broadcast/messages?from=&to=&q=&status=
 *   POST   /api/broadcast/send                      { template, items: [{ ca_id, recipients: ["+63 917 …"] }] }
 *   POST   /api/broadcast/refresh                   pull the latest statuses from Brevo
 *   GET    /api/broadcast/templates · POST · PUT /{id} · DELETE /{id}
 *   POST   /api/broadcast/webhook/{token}           Brevo calls this (public route, token from .env)
 *
 * .env (never in git):  BREVO_API_KEY=…  BREVO_SMS_SENDER=IGB  BREVO_WEBHOOK_TOKEN=<long random>
 * config/services.php:  'brevo' => ['key' => env('BREVO_API_KEY'), 'sms_sender' => env('BREVO_SMS_SENDER', 'IGB'), 'webhook_token' => env('BREVO_WEBHOOK_TOKEN')],
 */
class BroadcastController extends Controller
{
    const VOID = 5, CANCELLED = 9, UNPAID = 2, PARTIAL = 3;
    const API = 'https://api.brevo.com/v3/transactionalSMS';
    const TAG = 'igb-broadcast';
    // a later status never goes back to an earlier one (sent → accepted → delivered); a failure always shows
    const RANK = ['queued' => 0, 'sent' => 1, 'accepted' => 2, 'delivered' => 3, 'replied' => 4];
    const FAIL = ['soft_bounce', 'hard_bounce', 'rejected', 'blocked', 'unsubscribed', 'error', 'skipped'];

    private static array $cols = [];

    private function cols(string $t): array
    {
        return self::$cols[$t] ??= Schema::hasTable($t) ? Schema::getColumnListing($t) : [];
    }

    private function pick(string $t, array $names): ?string
    {
        foreach ($names as $n) if (in_array($n, $this->cols($t), true)) return $n;
        return null;
    }

    private function clientNameSql(string $a = 'C'): string
    {
        $col = $this->pick('m_client', ['registered_name', 'client_name', 'business_name', 'company_name']);
        $person = "TRIM(CONCAT_WS(' ', {$a}.first_name, {$a}.last_name))";
        return $col ? "COALESCE(NULLIF(TRIM({$a}.{$col}), ''), {$person})" : $person;
    }

    /** "+63 917 123 4567" / "0917…" / "917…" → "639171234567" (Brevo wants the country code without +) · null if not a PH mobile */
    public static function msisdn(?string $v): ?string
    {
        $d = preg_replace('/\D/', '', (string) $v);
        if (str_starts_with($d, '63')) $d = substr($d, 2);
        elseif (str_starts_with($d, '0')) $d = substr($d, 1);
        return preg_match('/^9\d{9}$/', $d) ? '63' . $d : null;
    }

    private static function pretty(string $msisdn): string
    {
        $d = substr($msisdn, 2);
        return '+63 ' . substr($d, 0, 3) . ' ' . substr($d, 3, 3) . ' ' . substr($d, 6);
    }

    private function brevo(): array
    {
        $c = config('services.brevo', []);
        return [(string) ($c['key'] ?? ''), (string) ($c['sms_sender'] ?? 'IGB'), (string) ($c['webhook_token'] ?? '')];
    }

    /* =====================================================================
       Open billings per business
       ===================================================================== */
    private function balances(): array
    {
        $paid = DB::table('t_payment')->whereNotNull('service_id')->groupBy('service_id')->selectRaw('service_id, SUM(amount) AS paid');
        $net = '(COALESCE(S.total_service_fee,0) + COALESCE(S.inherited_vat,0) - COALESCE(S.inherited_wh,0) - COALESCE(S.inherited_discount_amount,0))';
        $rows = DB::table('t_service as S')->leftJoinSub($paid, 'P', 'P.service_id', '=', 'S.id')
            ->whereIn('S.invoice_status_id', [self::UNPAID, self::PARTIAL])
            ->groupBy('S.ca_id', 'S.service_period')
            ->selectRaw("S.ca_id, S.service_period, SUM({$net} - COALESCE(P.paid,0)) AS bal, COUNT(*) AS n, MIN(S.prep_target_date) AS due")
            ->get();
        $out = [];
        foreach ($rows as $r) {
            $b = round((float) $r->bal, 2);
            if ($b <= 0.009) continue;
            $o = &$out[(int) $r->ca_id];
            $o['balance'] = ($o['balance'] ?? 0) + $b;
            $o['services'] = ($o['services'] ?? 0) + (int) $r->n;
            $o['periods'][] = ['period' => (string) $r->service_period, 'balance' => $b];
            unset($o);
        }
        return $out;
    }

    public function billings(Request $request)
    {
        $d = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'only_open' => ['nullable', 'boolean']]);
        $onlyOpen = $request->boolean('only_open', true);
        $bal = $this->balances();
        $trade = $this->pick('m_client_account', ['trade_name', 'business_name', 'name']) ?? 'trade_name';

        $q = DB::table('m_client_account as A')->leftJoin('m_client as C', 'C.client_num', '=', 'A.client_num')
            ->when($onlyOpen, fn ($w) => $w->whereIn('A.id', array_keys($bal) ?: [0]))
            ->when(trim((string) ($d['q'] ?? '')), function ($w, $v) use ($trade) {
                $like = '%' . addcslashes($v, '%_\\') . '%';
                $w->where(fn ($x) => $x->where("A.{$trade}", 'like', $like)->orWhere('A.client_num', 'like', $like)
                    ->orWhereRaw($this->clientNameSql() . ' LIKE ?', [$like]));
            });
        $rows = $q->get(['A.id', 'A.client_num', 'A.branch_code', DB::raw("A.{$trade} AS trade_name"),
            DB::raw($this->clientNameSql() . ' AS client_name'), DB::raw('C.first_name AS first_name'),
            DB::raw('C.phone_num AS client_phone'), DB::raw('A.phone_num AS account_phone')]);

        // last SMS per business
        $last = Schema::hasTable('t_broadcast_sms')
            ? DB::table('t_broadcast_sms')->whereIn('id', DB::table('t_broadcast_sms')->whereIn('ca_id', $rows->pluck('id')->all() ?: [0])
                ->groupBy('ca_id')->selectRaw('MAX(id)'))->get()->keyBy('ca_id') : collect();

        // last SMS per client (one SMS for the whole client)
        $lastC = Schema::hasTable('t_broadcast_sms')
            ? DB::table('t_broadcast_sms')->whereIn('id', DB::table('t_broadcast_sms')->whereIn('client_num', $rows->pluck('client_num')->filter()->unique()->values()->all() ?: [''])
                ->groupBy('client_num')->selectRaw('MAX(id)'))->get()->keyBy('client_num') : collect();

        $out = $rows->map(function ($r) use ($bal, $last, $lastC) {
            // mobile numbers: the client's (Contact, several) + the business's own, PH mobiles only, no repeats
            $nums = [];
            foreach (preg_split('/\s*[,;\/]\s*/', trim($r->client_phone . ',' . $r->account_phone)) as $p) {
                if ($m = self::msisdn($p)) $nums[$m] = self::pretty($m);
            }
            $b = $bal[(int) $r->id] ?? ['balance' => 0, 'services' => 0, 'periods' => []];
            $l = $lastC[$r->client_num] ?? $last[(int) $r->id] ?? null;
            return [
                'ca_id' => (int) $r->id, 'client_num' => $r->client_num, 'branch_code' => $r->branch_code,
                'client_name' => $r->client_name, 'first_name' => $r->first_name, 'trade_name' => $r->trade_name,
                'mobiles' => array_values($nums),
                'balance' => round($b['balance'], 2), 'services' => $b['services'], 'periods' => $b['periods'],
                'last_sms' => $l ? ['status' => $l->status, 'date' => (string) $l->created_at, 'recipient' => self::pretty($l->recipient)] : null,
            ];
        })->sortBy(fn ($r) => strtolower($r['client_name'] . ' ' . $r['trade_name']))->values();

        [$key, $sender] = $this->brevo();
        return response()->json(['rows' => $out, 'ready' => $key !== '', 'sender' => $sender]);
    }

    /* =====================================================================
       Send
       ===================================================================== */
    public function send(Request $request)
    {
        $d = $request->validate([
            'template' => ['required', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.ca_id' => ['nullable', 'integer', 'required_without:items.*.client_num'],
            'items.*.client_num' => ['nullable', 'string', 'max:50'],
            'items.*.ca_ids' => ['nullable', 'array', 'max:100'],          // the client's businesses ticked in the popup (blank = all with a balance)
            'items.*.ca_ids.*' => ['integer'],
            'items.*.recipients' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.recipients.*' => ['string', 'max:30'],
        ], ['items.*.recipients.required' => 'Pick at least one mobile number for every business.']);
        [$key, $sender, $token] = $this->brevo();
        if ($key === '') return response()->json(['message' => 'Brevo is not set up: add BREVO_API_KEY to .env, then php artisan optimize:clear.'], 422);

        $bal = $this->balances();
        $trade = $this->pick('m_client_account', ['trade_name', 'business_name', 'name']) ?? 'trade_name';
        $nums = collect($d['items'])->pluck('client_num')->filter()->all();
        $accAll = DB::table('m_client_account as A')->leftJoin('m_client as C', 'C.client_num', '=', 'A.client_num')
            ->where(fn ($w) => $w->whereIn('A.id', collect($d['items'])->pluck('ca_id')->filter()->all() ?: [0])->orWhereIn('A.client_num', $nums ?: ['']))
            ->get(['A.id', 'A.client_num', DB::raw("A.{$trade} AS trade_name"), DB::raw($this->clientNameSql() . ' AS client_name'), 'C.first_name']);
        $acc = $accAll->keyBy('id');
        $byClient = $accAll->groupBy('client_num');
        $user = $request->user();
        $who = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? $user->username ?? $user->email ?? null);
        $webUrl = $token !== '' ? rtrim((string) config('app.url'), '/') . '/api/broadcast/webhook/' . $token : null;

        $sent = $failed = 0;
        $errors = [];
        foreach ($d['items'] as $it) {
            if (!empty($it['client_num'])) {
                // one SMS for the client: every business with a balance → total amount, their names, their periods
                $only = array_map('intval', $it['ca_ids'] ?? []);
                $list = ($byClient[$it['client_num']] ?? collect())
                    ->filter(fn ($x) => isset($bal[(int) $x->id]) && (!$only || in_array((int) $x->id, $only, true)))->values();
                if ($list->isEmpty()) $list = ($byClient[$it['client_num']] ?? collect())->take(1);
                if ($list->isEmpty()) continue;
                $first = $list[0];
                $a = (object) ['id' => null, 'client_num' => $first->client_num, 'client_name' => $first->client_name, 'first_name' => $first->first_name,
                    'trade_name' => $list->pluck('trade_name')->filter()->unique()->implode(', ')];
                $b = ['balance' => $list->sum(fn ($x) => $bal[(int) $x->id]['balance'] ?? 0),
                    'periods' => $list->flatMap(fn ($x) => $bal[(int) $x->id]['periods'] ?? [])->all()];
            } else {
                $a = $acc[(int) $it['ca_id']] ?? null;
                if (!$a) continue;
                $b = $bal[(int) $a->id] ?? ['balance' => 0, 'periods' => []];
            }
            $periods = implode(', ', array_values(array_unique(array_map(fn ($p) => $p['period'], $b['periods']))));
            $msg = $this->render($d['template'], $a, (float) $b['balance'], $periods);
            foreach (array_unique($it['recipients']) as $raw) {
                $to = self::msisdn($raw);
                if (!$to) { $failed++; $errors[] = "{$a->client_name}: {$raw} is not a PH mobile number"; continue; }
                $id = DB::table('t_broadcast_sms')->insertGetId([
                    'ca_id' => $a->id, 'client_num' => $a->client_num, 'client_name' => $a->client_name, 'trade_name' => mb_substr((string) $a->trade_name, 0, 200),
                    'recipient' => $to, 'message' => $msg, 'amount' => round((float) $b['balance'], 2), 'periods' => $periods,
                    'status' => 'queued', 'sent_by' => $user->id ?? null, 'sent_by_name' => $who ? mb_substr($who, 0, 150) : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                try {
                    $res = Http::timeout(20)->acceptJson()->withHeaders(['api-key' => $key])->post(self::API . '/send', array_filter([
                        'sender' => mb_substr($sender, 0, 11), 'recipient' => $to, 'content' => $msg, 'type' => 'transactional',
                        'tag' => self::TAG, 'webUrl' => $webUrl, 'unicodeEnabled' => (bool) preg_match('/[^\x00-\x7F]/', $msg),
                    ], fn ($v) => $v !== null));
                    if ($res->successful()) {
                        DB::table('t_broadcast_sms')->where('id', $id)->update(['brevo_message_id' => (string) ($res->json('messageId') ?? ''),
                            'status' => 'sent', 'status_at' => now(), 'updated_at' => now()]);
                        $sent++;
                    } else {
                        $err = (string) ($res->json('message') ?? $res->body());
                        DB::table('t_broadcast_sms')->where('id', $id)->update(['status' => 'error', 'error' => mb_substr($err, 0, 500), 'status_at' => now(), 'updated_at' => now()]);
                        $failed++;
                        $errors[] = "{$a->trade_name} ({$raw}): {$err}";
                    }
                } catch (\Throwable $e) {
                    DB::table('t_broadcast_sms')->where('id', $id)->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 500), 'status_at' => now(), 'updated_at' => now()]);
                    $failed++;
                    $errors[] = "{$a->trade_name} ({$raw}): could not reach Brevo";
                    Log::warning('[broadcast] ' . $e->getMessage());
                }
            }
        }
        return response()->json([
            'sent' => $sent, 'failed' => $failed, 'errors' => array_slice($errors, 0, 20),
            'message' => $failed ? "{$sent} sent, {$failed} failed." : "{$sent} SMS sent.",
        ], $sent || !$failed ? 200 : 422);
    }

    /** {client} {first_name} {business} {amount} {periods} {client_num} */
    private function render(string $tpl, object $a, float $amount, string $periods): string
    {
        return strtr($tpl, [
            '{client}' => (string) $a->client_name, '{first_name}' => (string) ($a->first_name ?: $a->client_name),
            '{business}' => (string) $a->trade_name, '{amount}' => number_format($amount, 2),
            '{periods}' => $periods !== '' ? $periods : 'your account', '{client_num}' => (string) $a->client_num,
        ]);
    }

    /* =====================================================================
       Messages + status
       ===================================================================== */
    public function messages(Request $request)
    {
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date'], 'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'string', 'max:20']]);
        if (!Schema::hasTable('t_broadcast_sms')) return response()->json([]);
        $rows = DB::table('t_broadcast_sms')
            ->whereBetween('created_at', [$d['from'] . ' 00:00:00', $d['to'] . ' 23:59:59'])
            ->when($d['status'] ?? null, fn ($w, $v) => $v === 'failed' ? $w->whereIn('status', self::FAIL) : $w->where('status', $v))
            ->when(trim((string) ($d['q'] ?? '')), function ($w, $v) {
                $like = '%' . addcslashes($v, '%_\\') . '%';
                $w->where(fn ($x) => $x->where('client_name', 'like', $like)->orWhere('trade_name', 'like', $like)
                    ->orWhere('recipient', 'like', '%' . preg_replace('/\D/', '', $v) . '%')->orWhere('message', 'like', $like));
            })
            ->orderByDesc('id')->limit(3000)->get();
        return response()->json($rows->map(fn ($r) => [
            'id' => $r->id, 'date' => (string) $r->created_at, 'client_name' => $r->client_name, 'trade_name' => $r->trade_name,
            'recipient' => self::pretty($r->recipient), 'message' => $r->message, 'amount' => (float) $r->amount, 'periods' => $r->periods,
            'status' => $r->status, 'status_at' => (string) $r->status_at, 'error' => $r->error, 'sent_by' => $r->sent_by_name,
            'events' => $r->events ? json_decode($r->events, true) : [],
        ]));
    }

    /** POST /api/broadcast/refresh: Brevo's SMS events of the last 30 days → statuses */
    public function refresh()
    {
        [$key] = $this->brevo();
        if ($key === '') return response()->json(['message' => 'Brevo is not set up (BREVO_API_KEY).'], 422);
        $updated = 0;
        try {
            for ($offset = 0, $page = 0; $page < 20; $page++, $offset += 2500) {
                $res = Http::timeout(30)->acceptJson()->withHeaders(['api-key' => $key])
                    ->get(self::API . '/statistics/events', ['days' => 30, 'tags' => self::TAG, 'limit' => 2500, 'offset' => $offset, 'sort' => 'asc']);
                if (!$res->successful()) return response()->json(['message' => 'Brevo: ' . ($res->json('message') ?? $res->status())], 502);
                $events = $res->json('events') ?? [];
                foreach ($events as $e) $updated += $this->apply((string) ($e['messageId'] ?? ''), (string) ($e['event'] ?? ''), (string) ($e['date'] ?? ''), (string) ($e['reason'] ?? ''));
                if (count($events) < 2500) break;
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Could not reach Brevo.'], 502);
        }
        return response()->json(['updated' => $updated, 'message' => "Statuses updated ({$updated})."]);
    }

    /** POST /api/broadcast/webhook/{token}: Brevo calls this for each SMS event */
    public function webhook(Request $request, string $token)
    {
        [, , $want] = $this->brevo();
        if ($want === '' || !hash_equals($want, $token)) return response()->json(['message' => 'Forbidden'], 403);
        $p = $request->all();
        $this->apply((string) ($p['messageId'] ?? $p['message_id'] ?? $p['id'] ?? ''), (string) ($p['msg_status'] ?? $p['event'] ?? $p['status'] ?? ''),
            (string) ($p['date'] ?? $p['ts_event'] ?? ''), (string) ($p['reason'] ?? $p['description'] ?? ''));
        return response()->json(['ok' => true]);
    }

    /** one Brevo event → the message's status (+ its event list) · returns 1 when something changed */
    private function apply(string $mid, string $event, string $date, string $reason): int
    {
        if ($mid === '' || $event === '') return 0;
        $m = DB::table('t_broadcast_sms')->where('brevo_message_id', $mid)->first();
        if (!$m) return 0;
        $st = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $event));                 // softBounces → soft_bounces
        $st = rtrim(str_replace(['soft_bounces', 'hard_bounces', 'replies'], ['soft_bounce', 'hard_bounce', 'replied'], $st), 's');
        $st = ['deliver' => 'delivered', 'accept' => 'accepted', 'reject' => 'rejected', 'block' => 'blocked', 'unsubscribe' => 'unsubscribed', 'repli' => 'replied',
            'sent' => 'sent', 'skipped' => 'skipped'][$st] ?? $st;

        $events = $m->events ? json_decode($m->events, true) : [];
        foreach ($events as $e) if (($e['event'] ?? '') === $st && ($e['date'] ?? '') === $date) return 0;   // already have it
        $events[] = ['event' => $st, 'date' => $date, 'reason' => $reason];

        $cur = $m->status;
        $new = in_array($st, self::FAIL, true) ? $st
            : ((self::RANK[$st] ?? -1) > (self::RANK[$cur] ?? -1) && !in_array($cur, self::FAIL, true) ? $st : $cur);
        DB::table('t_broadcast_sms')->where('id', $m->id)->update([
            'status' => $new, 'status_at' => $new !== $cur ? now() : $m->status_at,
            'error' => in_array($st, self::FAIL, true) && $reason !== '' ? mb_substr($reason, 0, 500) : $m->error,
            'events' => json_encode($events), 'updated_at' => now(),
        ]);
        return 1;
    }

    /* =====================================================================
       Templates
       ===================================================================== */
    public function templates()
    {
        return response()->json(Schema::hasTable('m_broadcast_template')
            ? DB::table('m_broadcast_template')->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'body', 'is_default']) : []);
    }

    public function templateSave(Request $request, ?int $id = null)
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:100'], 'body' => ['required', 'string', 'max:1000'], 'is_default' => ['nullable', 'boolean']]);
        $row = ['name' => trim($d['name']), 'body' => $d['body'], 'is_default' => !empty($d['is_default']) ? 1 : 0, 'updated_at' => now()];
        if ($row['is_default']) DB::table('m_broadcast_template')->update(['is_default' => 0]);
        if ($id) DB::table('m_broadcast_template')->where('id', $id)->update($row);
        else $id = DB::table('m_broadcast_template')->insertGetId($row + ['created_at' => now()]);
        return response()->json(['id' => $id, 'message' => 'Template saved.']);
    }

    public function templateDelete(int $id)
    {
        DB::table('m_broadcast_template')->where('id', $id)->delete();
        return response()->json(['message' => 'Template deleted.']);
    }
}