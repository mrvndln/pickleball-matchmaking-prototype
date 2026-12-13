<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminSubscriptionTransactionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->validatedFilters($request);
        $query = $this->filteredQuery($filters);

        $summary = (clone $query)
            ->selectRaw('COUNT(*) as transaction_count, COALESCE(SUM(amount), 0) as revenue, COALESCE(AVG(amount), 0) as average_transaction')
            ->first();

        $byPlan = (clone $query)
            ->selectRaw('plan_name, COUNT(*) as transaction_count, COALESCE(SUM(amount), 0) as revenue')
            ->groupBy('plan_name')
            ->orderByDesc('revenue')
            ->get();

        $transactions = (clone $query)
            ->with([
                'tenant:id,subscription_status,subscription_ends_at,trial_ends_at',
                'confirmer:id,name',
            ])
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20);
        $transactions->through(fn (SubscriptionTransaction $transaction) => [
            ...$transaction->toArray(),
            'payment_time_recorded' => $transaction->hasRecordedPaymentTime(),
            'current_subscription_status' => $transaction->tenant?->effective_subscription_status ?? 'deleted',
            'confirmed_by_name' => $transaction->confirmer?->name,
        ]);

        return response()->json([
            'summary' => [
                'transaction_count' => (int) $summary->transaction_count,
                'revenue' => (string) $summary->revenue,
                'average_transaction' => (string) $summary->average_transaction,
            ],
            'by_plan' => $byPlan,
            'transactions' => $transactions,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->validatedFilters($request);
        $query = $this->filteredQuery($filters)
            ->with([
                'tenant:id,subscription_status,subscription_ends_at,trial_ends_at',
                'confirmer:id,name',
            ])
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        return response()->streamDownload(function () use ($query) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'Paid at',
                'Club',
                'Owner email',
                'Plan',
                'Amount',
                'Currency',
                'Payment method',
                'Reference',
                'Period starts',
                'Period ends',
                'Current club status',
                'Confirmed by',
            ]);

            foreach ($query->lazy(500) as $transaction) {
                fputcsv($output, [
                    $transaction->hasRecordedPaymentTime()
                        ? $transaction->paid_at->format('Y-m-d H:i:s')
                        : $transaction->paid_at->toDateString().' (time not recorded)',
                    $this->safeSpreadsheetCell($transaction->club_name),
                    $this->safeSpreadsheetCell($transaction->owner_email),
                    $this->safeSpreadsheetCell($transaction->plan_name),
                    $transaction->amount,
                    $transaction->currency,
                    $this->safeSpreadsheetCell($transaction->payment_method),
                    $this->safeSpreadsheetCell($transaction->reference),
                    $transaction->period_starts_at->toIso8601String(),
                    $transaction->period_ends_at->toIso8601String(),
                    $transaction->tenant?->effective_subscription_status ?? 'deleted',
                    $this->safeSpreadsheetCell($transaction->confirmer?->name),
                ]);
            }

            fclose($output);
        }, 'court-flow-transactions.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['sometimes', 'nullable', 'in:all,trial,active,pending,suspended,expired,deleted'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
    }

    private function filteredQuery(array $filters): Builder
    {
        $query = SubscriptionTransaction::query();

        if (! empty($filters['from'])) {
            $query->whereDate('paid_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('paid_at', '<=', $filters['to']);
        }
        if (! empty($filters['plan_id'])) {
            $query->where('subscription_plan_id', $filters['plan_id']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function (Builder $builder) use ($search) {
                $builder->where('club_name', 'like', "%{$search}%")
                    ->orWhere('owner_email', 'like', "%{$search}%")
                    ->orWhere('plan_name', 'like', "%{$search}%")
                    ->orWhere('reference', 'like', "%{$search}%")
                    ->orWhere('payment_method', 'like', "%{$search}%");
            });
        }

        $status = $filters['status'] ?? 'all';
        if ($status !== 'all') {
            if ($status === 'deleted') {
                return $query->whereNull('tenant_id');
            }

            $query->whereHas('tenant', function (Builder $builder) use ($status) {
                $builder->where(function (Builder $statusQuery) use ($status) {
                    if ($status === 'expired') {
                        $statusQuery->where('subscription_status', 'expired')
                            ->orWhere(function (Builder $active) {
                                $active->where('subscription_status', 'active')
                                    ->whereNotNull('subscription_ends_at')
                                    ->where('subscription_ends_at', '<=', now());
                            })
                            ->orWhere(function (Builder $trial) {
                                $trial->where('subscription_status', 'trial')
                                    ->where(function (Builder $trialEnds) {
                                        $trialEnds->whereNull('trial_ends_at')
                                            ->orWhere('trial_ends_at', '<=', now());
                                    });
                            });

                        return;
                    }

                    if ($status === 'active') {
                        $statusQuery->where('subscription_status', 'active')
                            ->where(function (Builder $active) {
                                $active->whereNull('subscription_ends_at')
                                    ->orWhere('subscription_ends_at', '>', now());
                            });

                        return;
                    }

                    if ($status === 'trial') {
                        $statusQuery->where('subscription_status', 'trial')
                            ->where('trial_ends_at', '>', now());

                        return;
                    }

                    $statusQuery->where('subscription_status', $status);
                });
            });

        }

        return $query;
    }

    private function safeSpreadsheetCell(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[\s]*[=+\-@]/', $value) ? "'".$value : $value;
    }
}
