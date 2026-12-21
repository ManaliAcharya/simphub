<?php

namespace Modules\Inbound\Http\Controllers\PartnerApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Modules\Inbound\Models\ApiPartner;
use Modules\Inbound\Models\Client;
use Modules\Inbound\Services\PartnerApi\PartnerApiConfig;
use Modules\Inbound\Services\PartnerApi\PartnerApiException;
use Modules\Inbound\Services\PartnerApi\PartnerApiQuery;
use Modules\Inbound\Services\PartnerApi\PartnerApiResponse as Answer;
use Modules\Inbound\Services\PartnerApi\PartnerTransactionReport;

/** The signed, read-only Public API endpoints. PartnerApiAuth has already checked the caller. */
class ClientsController extends Controller
{
    public function __construct(
        private readonly PartnerApiConfig $config,
        private readonly PartnerTransactionReport $report,
    ) {}

    /** GET /api/v1/clients: the clients this partner may read. */
    public function index(Request $request): JsonResponse
    {
        try {
            $query         = PartnerApiQuery::strict($request->query(), ['page', 'pageSize']);
            [$page, $size] = PartnerApiQuery::paging($query);
        } catch (PartnerApiException $e) {
            return Answer::error($request, $e->status, $e->errorCode, $e->getMessage(), $e->details);
        }

        $clients = $this->partner($request)->clients()->orderBy('client_name')->orderBy('clients.id');
        $total   = (clone $clients)->count();
        $items   = $clients->forPage($page, $size)->get()->map(fn (Client $c) => [
            'client_id' => (string) $c->id,
            'name'      => (string) $c->client_name,
            'timezone'  => $this->config->timezoneFor($c),
        ])->all();

        return Answer::ok($request, ['items' => $items] + PartnerApiQuery::pageBlock($page, $size, $total));
    }

    /** GET /api/v1/clients/{client_id}/transactions */
    public function transactions(Request $request, string $client_id): JsonResponse
    {
        $client = Str::isUuid($client_id)
            ? $this->partner($request)->clients()->whereKey($client_id)->first()
            : null;
        if (! $client) {
            // Same answer for "no such client" and "not yours", so partners cannot probe.
            return Answer::error($request, 404, 'client_not_found', 'No client with this id is available to this client id.');
        }

        try {
            return Answer::ok($request, $this->report->run($client, $request->query()));
        } catch (PartnerApiException $e) {
            return Answer::error($request, $e->status, $e->errorCode, $e->getMessage(), $e->details);
        }
    }

    private function partner(Request $request): ApiPartner
    {
        return $request->attributes->get('partner_api.partner');
    }
}
