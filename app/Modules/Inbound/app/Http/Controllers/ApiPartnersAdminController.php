<?php

namespace Modules\Inbound\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Audit\Services\AuditLogger;
use Modules\Inbound\Models\ApiPartner;
use Modules\Inbound\Models\ApiPartnerKey;
use Modules\Inbound\Models\ApiPartnerSecret;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Services\PartnerApi\PartnerApiConfig;
use Modules\Inbound\Services\PartnerApi\PartnerApiCredentials as Credentials;
use Modules\Inbound\Services\PartnerApi\PartnerApiScopes;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Admin > API Partners (super-admins only): who may call the SimpHub Public API, with which
 * scopes, for which clients. Secrets and sandbox private keys are shown once and never stored.
 */
class ApiPartnersAdminController extends Controller
{
    /** At most two active secrets: the current one and the one a partner is switching to. */
    private const MAX_ACTIVE_SECRETS = 2;

    public function __construct(private readonly PartnerApiConfig $config) {}

    public function index(): View
    {
        $this->guard();

        return view('inbound::api-partners.index', [
            'partners' => ApiPartner::query()->withCount('clients')->orderBy('name')->get(),
            'clients'  => $this->allClients(),
            'scopes'   => PartnerApiScopes::all(),
            'signing'  => $this->signingInfo(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->guard();
        $data = $this->validateAccess($request, true);

        [$partner, $secret, $sandbox] = DB::transaction(function () use ($data, $request) {
            $partner = ApiPartner::query()->create([
                'name'          => $data['name'],
                'contact_email' => $data['contact_email'] ?? null,
                'client_id'     => Credentials::newClientId(),
                'status'        => ApiPartner::STATUS_ACTIVE,
                'scopes'        => $data['scopes'],
                'ip_allowlist'  => $data['ip_allowlist'],
                'created_by'    => $request->user()?->getKey(),
            ]);
            $partner->clients()->sync($data['clients']);
            $secret  = $this->newSecret($partner);
            $sandbox = $request->boolean('sandbox_key') ? $this->newSandboxKey($partner) : null;

            return [$partner, $secret, $sandbox];
        });

        $this->audit('API_PARTNER_CREATED', $partner, $request, [
            'name' => $partner->name, 'scopes' => $partner->scopeList(), 'clients' => $data['clients'], 'sandbox_key' => $sandbox['key_id'] ?? null,
        ]);

        return redirect()->route('inbound.api-partners.show', $partner)->with('partner_credentials', [
            'client_id' => $partner->client_id, 'client_secret' => $secret,
            'key_id' => $sandbox['key_id'] ?? null, 'private_key' => $sandbox['private_key'] ?? null,
        ]);
    }

    public function show(ApiPartner $partner): View
    {
        $this->guard();

        return view('inbound::api-partners.show', [
            'partner'   => $partner->load(['clients' => fn ($q) => $q->orderBy('client_name')]),
            'secrets'   => $partner->secrets()->orderByDesc('created_at')->get(),
            'keys'      => $partner->keys()->orderByDesc('created_at')->get(),
            'logs'      => $partner->logs()->orderByDesc('id')->limit(100)->get(),
            'clients'   => $this->allClients(),
            'scopes'    => PartnerApiScopes::all(),
            'signing'   => $this->signingInfo(),
            'timezones' => \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'US'),
            'defaultTz' => $this->config->defaultTimezone(),
        ]);
    }

    public function update(Request $request, ApiPartner $partner): RedirectResponse
    {
        $this->guard();
        $data   = $this->validateAccess($request, false);
        $before = ['scopes' => $partner->scopeList(), 'clients' => $partner->clients()->pluck('clients.id')->all(), 'ip_allowlist' => $partner->ip_allowlist];

        DB::transaction(function () use ($partner, $data) {
            $partner->update([
                'name' => $data['name'], 'contact_email' => $data['contact_email'] ?? null,
                'scopes' => $data['scopes'], 'ip_allowlist' => $data['ip_allowlist'],
            ]);
            $partner->clients()->sync($data['clients']);
        });

        $this->audit('API_PARTNER_UPDATED', $partner, $request, [
            'before' => $before,
            'after'  => ['scopes' => $data['scopes'], 'clients' => $data['clients'], 'ip_allowlist' => $data['ip_allowlist']],
        ]);

        return back()->with('status', 'Access saved. Scope changes apply to the partner\'s next token; client and IP changes apply at once.');
    }

    public function rotateSecret(Request $request, ApiPartner $partner): RedirectResponse
    {
        $this->guard();
        if ($partner->status === ApiPartner::STATUS_REVOKED) {
            return back()->withErrors(['secret' => 'This partner is revoked.']);
        }
        if ($partner->secrets()->whereNull('revoked_at')->count() >= self::MAX_ACTIVE_SECRETS) {
            return back()->withErrors(['secret' => 'Revoke the old secret first: at most two can be active.']);
        }

        $secret = $this->newSecret($partner);
        $this->audit('API_PARTNER_SECRET_ROTATED', $partner, $request, ['hint' => substr($secret, -4)]);

        return back()->with('partner_credentials', ['client_id' => $partner->client_id, 'client_secret' => $secret, 'key_id' => null, 'private_key' => null]);
    }

    public function revokeSecret(Request $request, ApiPartner $partner, ApiPartnerSecret $secret): RedirectResponse
    {
        $this->guard();
        abort_unless($secret->api_partner_id === $partner->id, 404);
        $secret->forceFill(['revoked_at' => now()])->save();
        $this->audit('API_PARTNER_SECRET_REVOKED', $partner, $request, ['hint' => $secret->hint]);

        return back()->with('status', 'Secret …'.$secret->hint.' revoked. Tokens already issued stay valid until they expire; suspend the partner to stop them now.');
    }

    public function addKey(Request $request, ApiPartner $partner): RedirectResponse
    {
        $this->guard();
        $data = $request->validate([
            'key_id'     => ['required', 'string', 'regex:'.PartnerApiConfig::PARTNER_KEY_ID_PATTERN, Rule::unique('api_partner_keys', 'key_id')->where('api_partner_id', $partner->id)],
            'public_key' => ['required', 'string', 'max:2000'],
        ], ['key_id.regex' => 'Key id: 1 to 64 letters, digits, _ . - and not starting with smk_.']);

        $pem = PartnerApiConfig::pem($data['public_key']);
        if ($pem === null || ! PartnerApiConfig::isP256PublicKey($pem)) {
            return back()->withErrors(['public_key' => 'This is not an ECDSA P-256 public key in PEM form.'])->withInput();
        }

        $partner->keys()->create(['key_id' => $data['key_id'], 'public_key' => $pem, 'sandbox' => false]);
        $this->audit('API_PARTNER_KEY_ADDED', $partner, $request, ['key_id' => $data['key_id']]);

        return back()->with('status', 'Public key '.$data['key_id'].' added.');
    }

    public function generateKey(Request $request, ApiPartner $partner): RedirectResponse
    {
        $this->guard();
        $sandbox = $this->newSandboxKey($partner);
        $this->audit('API_PARTNER_SANDBOX_KEY_CREATED', $partner, $request, ['key_id' => $sandbox['key_id']]);

        return back()->with('partner_credentials', ['client_id' => $partner->client_id, 'client_secret' => null] + $sandbox);
    }

    public function revokeKey(Request $request, ApiPartner $partner, ApiPartnerKey $key): RedirectResponse
    {
        $this->guard();
        abort_unless($key->api_partner_id === $partner->id, 404);
        $key->forceFill(['revoked_at' => now()])->save();
        $this->audit('API_PARTNER_KEY_REVOKED', $partner, $request, ['key_id' => $key->key_id]);

        return back()->with('status', 'Key '.$key->key_id.' revoked. Requests signed with it are refused from now on.');
    }

    public function status(Request $request, ApiPartner $partner): RedirectResponse
    {
        $this->guard();
        $to = (string) $request->validate(['status' => ['required', Rule::in([ApiPartner::STATUS_ACTIVE, ApiPartner::STATUS_SUSPENDED, ApiPartner::STATUS_REVOKED])]])['status'];
        if ($partner->status === ApiPartner::STATUS_REVOKED) {
            return back()->withErrors(['status' => 'A revoked partner stays revoked. Create a new partner instead.']);
        }

        $from = $partner->status;
        DB::transaction(function () use ($partner, $to) {
            $partner->forceFill(['status' => $to, 'revoked_at' => $to === ApiPartner::STATUS_REVOKED ? now() : null])->save();
            if ($to !== ApiPartner::STATUS_ACTIVE) {
                // Live tokens stop at once.
                $partner->tokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            }
            if ($to === ApiPartner::STATUS_REVOKED) {
                $partner->secrets()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $partner->keys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            }
        });
        $this->audit('API_PARTNER_STATUS_CHANGED', $partner, $request, ['from' => $from, 'to' => $to]);

        return back()->with('status', 'Partner is now '.$to.'.');
    }

    public function clientTimezone(Request $request, ApiPartner $partner, string $clientId): RedirectResponse
    {
        $this->guard();
        $client = $partner->clients()->whereKey($clientId)->firstOrFail();
        $tz     = (string) $request->validate(['timezone' => ['nullable', 'string', 'max:64']])['timezone'];
        if ($tz !== '' && ! PartnerApiConfig::validTimezone($tz)) {
            return back()->withErrors(['timezone' => 'Unknown time zone.']);
        }

        $before = $client->timezone;
        $client->forceFill(['timezone' => $tz !== '' ? $tz : null])->save();
        AuditLogger::log('CLIENT_TIMEZONE_CHANGED', 'client', (string) $client->id, [
            'from' => $before, 'to' => $client->timezone, 'admin_id' => $request->user()?->getKey(),
        ], 'admin');

        return back()->with('status', $client->client_name.' now reads periods in '.$this->config->timezoneFor($client).'.');
    }

    // ---- helpers --------------------------------------------------------------------------

    /** Super-admins only; agents never, whatever their flags. */
    private function guard(): void
    {
        $user = auth()->user();
        abort_unless($user && ! $user->isAgent() && $user->is_super_admin, 403);
    }

    /** @return array{name: string, contact_email: ?string, scopes: list<string>, clients: list<string>, ip_allowlist: ?list<string>} */
    private function validateAccess(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'name'          => ['required', 'string', 'max:120'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'scopes'        => ['required', 'array', 'min:1'],
            'scopes.*'      => ['string', Rule::in(array_keys(PartnerApiScopes::all()))],
            'clients'       => ['nullable', 'array'],
            'clients.*'     => ['string', 'uuid', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'ip_allowlist'  => ['nullable', 'string', 'max:2000'],
        ], ['scopes.required' => 'Pick at least one scope.']);

        $ips = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['ip_allowlist'] ?? '')) ?: [])));
        foreach ($ips as $ip) {
            if (! $this->validIpOrRange($ip)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['ip_allowlist' => "\"{$ip}\" is not an IP address or CIDR range."]);
            }
        }

        return [
            'name'          => $data['name'],
            'contact_email' => $data['contact_email'] ?? null,
            'scopes'        => PartnerApiScopes::clean($data['scopes']),
            'clients'       => array_values(array_unique($data['clients'] ?? [])),
            'ip_allowlist'  => $ips !== [] ? $ips : null,
        ];
    }

    private function validIpOrRange(string $value): bool
    {
        [$ip, $bits] = array_pad(explode('/', $value, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return ctype_digit($bits) && (int) $bits <= $max && IpUtils::checkIp($ip, $value);
    }

    private function newSecret(ApiPartner $partner): string
    {
        $plain = Credentials::newSecret();
        $partner->secrets()->create(['secret_hash' => Credentials::hash($plain), 'hint' => substr($plain, -4)]);

        return $plain;
    }

    /** @return array{key_id: string, private_key: string} */
    private function newSandboxKey(ApiPartner $partner): array
    {
        [$private, $public] = PartnerApiConfig::generateKeyPair();
        $keyId = 'ptk_sandbox_'.now()->format('Ymd').'_'.strtolower(substr(bin2hex(random_bytes(3)), 0, 6));
        $partner->keys()->create(['key_id' => $keyId, 'public_key' => $public, 'sandbox' => true]);

        return ['key_id' => $keyId, 'private_key' => $private];
    }

    private function allClients()
    {
        return Client::query()->orderBy('client_name')->get(['id', 'client_name', 'timezone']);
    }

    private function signingInfo(): array
    {
        return [
            'key_id'     => $this->config->keyId(),
            'public_key' => $this->config->publicKey(),
            'problems'   => $this->config->problems(),
            'token_url'  => url('/api/oauth/token'),
            'base_url'   => rtrim(url('/'), '/'),
        ];
    }

    private function audit(string $event, ApiPartner $partner, Request $request, array $payload): void
    {
        AuditLogger::log($event, 'api_partner', (string) $partner->id, $payload + [
            'admin_id' => $request->user()?->getKey(), 'admin_email' => $request->user()?->email,
        ], 'admin');
    }
}
