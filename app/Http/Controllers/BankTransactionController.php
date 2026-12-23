<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Http\Controllers;

use App\Factory\BankTransactionFactory;
use App\Filters\BankTransactionFilters;
use App\Http\Requests\BankTransaction\BulkBankTransactionRequest;
use App\Http\Requests\BankTransaction\CreateBankTransactionRequest;
use App\Http\Requests\BankTransaction\DestroyBankTransactionRequest;
use App\Http\Requests\BankTransaction\EditBankTransactionRequest;
use App\Http\Requests\BankTransaction\MatchBankTransactionRequest;
use App\Http\Requests\BankTransaction\ShowBankTransactionRequest;
use App\Http\Requests\BankTransaction\StoreBankTransactionRequest;
use App\Http\Requests\BankTransaction\UpdateBankTransactionRequest;
use App\Jobs\Bank\MatchBankTransactions;
use App\Models\BankTransaction;
use App\Repositories\BankTransactionRepository;
use App\Transformers\BankTransactionTransformer;
use App\Utils\Traits\MakesHash;

class BankTransactionController extends BaseController
{
    use MakesHash;

    protected $entity_type = BankTransaction::class;

    protected $entity_transformer = BankTransactionTransformer::class;

    protected $bank_transaction_repo;

    public function __construct(BankTransactionRepository $bank_transaction_repo)
    {
        parent::__construct();

        $this->bank_transaction_repo = $bank_transaction_repo;
    }

    public function index(BankTransactionFilters $filters)
    {
        $bank_transactions = BankTransaction::filter($filters)->with('tags');

        return $this->listResponse($bank_transactions);
    }

    public function show(ShowBankTransactionRequest $request, BankTransaction $bank_transaction)
    {
        return $this->itemResponse($bank_transaction);
    }

    public function edit(EditBankTransactionRequest $request, BankTransaction $bank_transaction)
    {
        return $this->itemResponse($bank_transaction);
    }

    public function update(UpdateBankTransactionRequest $request, BankTransaction $bank_transaction)
    {
        //stubs for updating the model
        $bank_transaction = $this->bank_transaction_repo->save($request->all(), $bank_transaction);

        return $this->itemResponse($bank_transaction->fresh());
    }

    public function create(CreateBankTransactionRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $bank_transaction = BankTransactionFactory::create($user->company()->id, $user->id);

        return $this->itemResponse($bank_transaction);
    }

    public function store(StoreBankTransactionRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        //stub to store the model
        $bank_transaction = $this->bank_transaction_repo->save($request->all(), BankTransactionFactory::create($user->company()->id, $user->id));

        return $this->itemResponse($bank_transaction);
    }

    public function destroy(DestroyBankTransactionRequest $request, BankTransaction $bank_transaction)
    {
        $this->bank_transaction_repo->delete($bank_transaction);

        return $this->itemResponse($bank_transaction->fresh());
    }

    public function bulk(BulkBankTransactionRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $action = $request->input('action');
        $ids = $request->input('ids');

        $bank_transactions = BankTransaction::withTrashed()->company()->whereIn('id', $ids)->get();

        $not_edit_authorized = $bank_transactions->filter(function ($bank_transaction) use ($user) {
            return $user->cannot('edit', $bank_transaction);
        });

        if ($action == 'convert_matched' && $not_edit_authorized->isEmpty()) {
            $this->bank_transaction_repo->convert_matched($bank_transactions);

            return $this->listResponse(BankTransaction::withTrashed()->company()->whereIn('id', $ids));
        } elseif ($action == 'convert_matched') {
            return response()->json(['message' => 'Access denied'], 403);
        }

        if ($not_edit_authorized->isEmpty()) {
            $bank_transactions->each(function ($bank_transaction) use ($action) {
                $this->bank_transaction_repo->{$action}($bank_transaction);
            });
        }

        return $this->listResponse(BankTransaction::withTrashed()->whereIn('id', $ids)->company());
    }

    public function match(MatchBankTransactionRequest $request)
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $bts = (new MatchBankTransactions($user->company()->id, $user->company()->db, $request->all()))->handle();

        return $this->listResponse($bts);
    }
}
