<?php
declare(strict_types=1);

namespace Budgetcontrol\Wallet\Http\Controller;

use Ramsey\Uuid\Uuid as UuidUuid;
use Budgetcontrol\Wallet\Entity\Order;
use Budgetcontrol\Wallet\Entity\Filter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Budgetcontrol\Library\Model\Wallet;
use Webit\Wrapper\BcMath\BcMathNumber;
use Illuminate\Database\Capsule\Manager as DB;

class WalletController extends Controller {

    /**
     * Handle the index request.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments passed to the method.
     * @return Response
     */
    public function index(Request $request, Response $response, $argv): Response
    {
        $wallets = Wallet::from('aggregated_balances as wallets')->where('workspace_id', $argv['wsid']);

        // get filter by query params
        $filter = $request->getQueryParams()['filter'] ?? null;

        if(isset($filter['trashed']) && $filter['trashed'] == true) {
            $wallets->withTrashed();
        }

        if(!is_null(@$request->getQueryParams()['filters'])) {
            $filters = new Filter($request->getQueryParams()['filters']);
            $entries = $this->filters($wallets, $filters);
        }

        if(!is_null(@$request->getQueryParams()['order'])) {
            $order = new Order($request->getQueryParams()['order']);
            $this->orderBy($wallets, $order);
        }
        
        $wallets = $wallets->get();

        if(isset($filter['type'])) {
            $wallets = $wallets->filter(function ($wallet) use($filter) {
                return $wallet->type === $filter['type'];
            });
        }

        if(empty($wallets)) {
            return response(['message' => 'No wallets found'], 404);
        }

        return response($wallets->makeHidden(['opening_balance', 'payee_balance', 'goal_balance'])->toArray(), 200);
    }


    /**
     * Store a new wallet.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments passed to the method.
     * @return Response
     */
    public function store(Request $request, Response $response, $argv): Response
    {
        $bodyParams = $request->getParsedBody();
        $workspaceId = $argv['wsid'];

        $this->validate($bodyParams);

        $wallet = new Wallet();
        $wallet->uuid = UuidUuid::uuid4()->toString();
        $wallet->name = $bodyParams['name'];
        $wallet->color = $bodyParams['color'];
        $wallet->type = $bodyParams['type'];
        $wallet->currency = $bodyParams['currency'];
        $wallet->exclude_from_stats = $bodyParams['exclude_from_stats'] ?? false;
        $wallet->installement_value = $bodyParams['installement_value'];
        $wallet->installement_type = $bodyParams['installement_type'] ?? 'fixed';
        $wallet->payment_account = $bodyParams['payment_account'];
        $wallet->closing_date = $bodyParams['closing_date'];
        $wallet->invoice_date = $bodyParams['invoice_date'];
        $wallet->installement = $this->isInstillamentWallet($bodyParams['type']);
        $wallet->sorting = $bodyParams['sorting'] ?? 0;
        $wallet->credit_limit = $bodyParams['credit_limit'] ?? null;
        $wallet->voucher_value = $bodyParams['voucher_value'] ?? null;
        $wallet->workspace_id = $workspaceId;
        $wallet->balance = $bodyParams['balance'] ?? 0;
        $wallet->opening_balance = $wallet->getAttributes()['balance'];
        $wallet->save();

        return response($this->readWallet($wallet->uuid, (int) $workspaceId)->toArray(), 201);
    }

    /**
     * Show the wallet.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments.
     * @return Response
     */
    public function show(Request $request, Response $response, $argv): Response
    {
        $id = $argv['uuid'];
        $wallet = $this->readWallet($id, (int) $argv['wsid']);
        if (!$wallet) return response(['message' => 'Wallet not found'], 404);
        return response($wallet->toArray(), 200);
    }

    /**
     * Update a wallet.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments passed to the controller.
     * @return Response
     */
    public function update(Request $request, Response $response, $argv): Response
    {
        return DB::connection()->transaction(function () use ($request, $argv): Response {
            $bodyParams = $request->getParsedBody();

            $id = $argv['uuid'];
            $wallet = Wallet::where('workspace_id', $argv['wsid'])->where('uuid', $id)->lockForUpdate()->first();
            if(!$wallet) {
                return response(['message' => 'Wallet not found'], 404);
            }

            $bodyParams['installement_type'] = $bodyParams['installement_type'] ?? $wallet->installement_type ?? 'fixed';
            $this->validate($bodyParams);
            $bodyParams['installement'] = $this->isInstillamentWallet($bodyParams['type']);

            $balance = $bodyParams['balance'] ?? null;
            unset($bodyParams['balance'], $bodyParams['opening_balance'], $bodyParams['workspace_id'], $bodyParams['uuid'], $bodyParams['id']);
            $wallet->fill($bodyParams);
            $wallet->installement_type = $bodyParams['installement_type'];
            if ($balance !== null && !$this->isBankLinked($wallet)) {
                $this->setManualBalance($wallet, $balance);
            }
            $wallet->save();
            return response($this->readWallet($wallet->uuid, (int) $argv['wsid'])->toArray(), 200);
        });
    }

    /**
     * Destroy a wallet.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments passed to the controller.
     * @return Response
     */
    public function destroy(Request $request, Response $response, $argv): Response
    {
        $id = $argv['uuid'];
        $wallet = Wallet::where('uuid', $id)->first();
        if(!$wallet) {
            return response(['message' => 'Wallet not found'], 404);
        }
        $wallet->delete();

        return response(['message' => 'Wallet deleted'], 204);
    }

    /**
     * Destroy a wallet.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments passed to the controller.
     * @return Response
     */
    public function archive(Request $request, Response $response, $argv): Response
    {
        $id = $argv['uuid'];
        $wallet = Wallet::where('uuid', $id)->first();
        if(!$wallet) {
            return response(['message' => 'Wallet not found'], 404);
        }

        $wallet->archived = true;
        $wallet->save();

        return response(['message' => 'Wallet archived'], 204);
    }

    /**
     * Restores a wallet.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments passed to the controller.
     * @return Response
     */
    public function restore(Request $request, Response $response, $argv): Response
    {
        $id = $argv['uuid'];
        $wallet = Wallet::where('uuid', $id)->first();
        if(!$wallet) {
            return response(['message' => 'Wallet not found'], 404);
        }

        $wallet->archived = false;
        $wallet->save();

        return response($this->readWallet($wallet->uuid, (int) $argv['wsid'])->toArray(), 200);
    }

    /**
     * Handle the sorting of wallets.
     *
     * @param Request $request The HTTP request object.
     * @param Response $response The HTTP response object.
     * @param mixed $argv Additional arguments passed to the controller.
     * @return Response The response from the controller.
     */
    public function sorting(Request $request, Response $response, $argv): Response
    {
        $id = $argv['uuid'];
        $wallet = Wallet::where('uuid', $id)->first();
        if(!$wallet) {
            return response(['message' => 'Wallet not found'], 404);
        }

        $wallet->sorting = $request->getParsedBody()['sorting'];
        $wallet->save();

        return response($this->readWallet($wallet->uuid, (int) $argv['wsid'])->toArray(), 200);
    }

    /**
     * Retrieves the balance of a wallet.
     *
     * This method processes a request to get the balance information of a specific wallet.
     *
     * @param Request $request The HTTP request object
     * @param Response $response The HTTP response object
     * @param array $argv Additional arguments passed from the route
     * @return Response The HTTP response containing the wallet balance
     */
    public function balance(Request $request, Response $response, $argv): Response
    {
        $amount = $request->getParsedBody()['amount'] ?? null;
        if (!is_numeric($amount) || !is_finite((float) $amount)) {
            return response(['message' => 'Invalid balance'], 422);
        }
        return DB::connection()->transaction(function () use ($argv, $amount): Response {
            $wallet = Wallet::where('workspace_id', $argv['wsid'])->where('uuid', $argv['uuid'])->lockForUpdate()->first();
            if (!$wallet) return response(['message' => 'Wallet not found'], 404);
            if ($this->isBankLinked($wallet)) {
                return response(['message' => 'The bank manages this wallet balance'], 409);
            }
            $this->setManualBalance($wallet, $amount);
            $wallet->save();
            return response($this->readWallet($wallet->uuid, (int) $argv['wsid'])->toArray(), 200);
        });
    }

    private function readWallet(string $uuid, int $workspaceId): ?Wallet
    {
        return Wallet::from('aggregated_balances as wallets')->where('workspace_id', $workspaceId)
            ->where('uuid', $uuid)->first()?->makeHidden(['opening_balance', 'payee_balance', 'goal_balance']);
    }

    private function isBankLinked(Wallet $wallet): bool
    {
        return DB::table('sync_account_settings')->where('workspace_id', $wallet->workspace_id)
            ->where('account_id', $wallet->id)->exists();
    }

    private function setManualBalance(Wallet $wallet, mixed $amount): void
    {
        if (!is_numeric($amount) || !is_finite((float) $amount)) {
            throw new \InvalidArgumentException('Invalid balance');
        }
        // The shared model converts voucher units to money on assignment.
        $converted = clone $wallet;
        $converted->balance = (float) $amount;
        $current = DB::table('aggregated_balances')->where('id', $wallet->id)->value('balance');
        $opening = new BcMathNumber($wallet->opening_balance);
        $wallet->opening_balance = $opening->add($converted->getAttributes()['balance'])->sub($current)->toFloat();
    }

}
