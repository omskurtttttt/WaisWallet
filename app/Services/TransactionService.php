<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;

class TransactionService
{
    protected User $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function getTransactionsList(array $filters)
    {
        $query = $this->user->transactions()->with(['category', 'card']);

        // Search filter
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where('title', 'ilike', "%{$search}%"); // ilike for postgres
        }

        // Type filter
        if (! empty($filters['type']) && $filters['type'] !== 'all') {
            $query->where('type', $filters['type']);
        }

        // Category filter
        if (! empty($filters['category']) && $filters['category'] !== 'all') {
            $query->where('category_id', $filters['category']);
        }

        // Status filter
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        // Date range filter (timestamp bounds utilize the composite index on [user_id, transaction_date])
        try {
            $dateFrom = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : null;
            $dateTo = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : null;

            if ($dateFrom && $dateTo) {
                $query->whereBetween('transaction_date', [$dateFrom, $dateTo]);
            } elseif ($dateFrom) {
                $query->where('transaction_date', '>=', $dateFrom);
            } elseif ($dateTo) {
                $query->where('transaction_date', '<=', $dateTo);
            }
        } catch (InvalidFormatException) {
            // Ignore malformed date filter inputs gracefully
        }

        // Sorting
        $sortBy = $filters['sort_by'] ?? 'date';
        $sortOrder = $filters['sort_order'] ?? 'desc';

        if (! in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }

        if ($sortBy === 'amount') {
            $query->orderBy('amount', $sortOrder);
        } elseif ($sortBy === 'name') {
            $query->orderBy('title', $sortOrder);
        } else {
            $query->orderBy('transaction_date', $sortOrder);
        }

        // Secondary sorting to keep pagination stable
        $query->orderBy('created_at', 'desc');

        return $query->paginate(15)
            ->withQueryString()
            ->through(fn ($tx) => [
                'id' => $tx->id,
                'title' => $tx->title,
                'amount' => $tx->amount,
                'type' => $tx->type,
                'status' => $tx->status,
                'date' => $tx->transaction_date->format('Y-m-d'),
                'display_date' => $tx->transaction_date->format('M d, Y'),
                'notes' => $tx->notes,
                'category' => $tx->category ? [
                    'id' => $tx->category->id,
                    'name' => $tx->category->name,
                    'icon' => $tx->category->icon,
                    'color' => $tx->category->color,
                ] : null,
                'card' => $tx->card ? [
                    'id' => $tx->card->id,
                    'brand' => $tx->card->brand,
                    'last_four' => $tx->card->last_four,
                ] : null,
            ]);
    }

    public function getCategories()
    {
        return $this->user->categories()
            ->select('id', 'name', 'type', 'icon', 'color')
            ->orderBy('name')
            ->get();
    }

    public function getCards()
    {
        return $this->user->cards()
            ->where('is_active', true)
            ->withBalance()
            ->get()
            ->map(function ($card) {
                $balance = ($card->income_sum ?? 0) - ($card->expense_sum ?? 0);

                return [
                    'id' => $card->id,
                    'name' => $card->name,
                    'brand' => $card->brand,
                    'last_four' => $card->last_four,
                    'color' => $card->color,
                    'balance' => $balance,
                ];
            });
    }

    public function storeTransaction(array $validated)
    {
        $transaction = $this->user->transactions()->create($validated);

        if ($transaction->type === 'expense' && $transaction->category) {
            app(NotificationService::class)->checkBudgetAlerts($transaction->category, $transaction->transaction_date);
        }

        return $transaction;
    }

    public function updateTransaction(Transaction $transaction, array $validated)
    {
        $updated = $transaction->update($validated);

        if ($transaction->type === 'expense' && $transaction->category) {
            app(NotificationService::class)->checkBudgetAlerts($transaction->category, $transaction->transaction_date);
        }

        return $updated;
    }

    public function deleteTransaction(Transaction $transaction)
    {
        return $transaction->delete();
    }

    public function bulkDeleteTransactions(array $ids): int
    {
        return $this->user->transactions()
            ->whereIn('id', array_unique($ids))
            ->delete();
    }
}
