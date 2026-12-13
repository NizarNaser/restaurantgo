<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cancels a paid invoice the way bookkeeping requires: never by deleting or
 * editing it, but by issuing a reversal (Storno) invoice that mirrors it with
 * negated amounts. Totals over any period then net out, both invoices keep
 * their own number, and the original records who reversed it, when and why.
 */
class InvoiceReversalService
{
    public function __construct(private readonly AuditService $audit) {}

    public function reverse(Order $invoice, User $user, string $reason): Order
    {
        $reversal = DB::transaction(function () use ($invoice, $user, $reason) {
            $invoice = Order::whereKey($invoice->id)->lockForUpdate()->with('items')->firstOrFail();

            abort_unless($invoice->isPaid(), 422, 'Only a paid invoice can be reversed.');
            abort_if($invoice->isReversal(), 422, 'A reversal invoice cannot itself be reversed.');
            abort_if($invoice->reversed_at !== null, 422, 'This invoice has already been reversed.');

            $now = now();

            $reversal = Order::create([
                'tenant_id' => $invoice->tenant_id,
                'branch_id' => $invoice->branch_id,
                'table_number' => $invoice->table_number,
                'table_id' => $invoice->table_id,
                'opened_by_user_id' => $invoice->opened_by_user_id,
                'type' => $invoice->type,
                'source' => 'reversal',
                'customer_name' => $invoice->customer_name,
                'customer_phone' => $invoice->customer_phone,
                'status' => 'completed',
                'notes' => $reason,
                'subtotal' => -1 * (float) $invoice->subtotal,
                'total' => -1 * (float) $invoice->total,
                'discount_amount' => -1 * (float) $invoice->discount_amount,
                'balance_paid_amount' => -1 * (float) $invoice->balance_paid_amount,
                'currency' => $invoice->currency,
                'tracking_code' => Str::upper(Str::random(8)),
                'payment_status' => Order::PAYMENT_STATUS_PAID,
                'payment_method' => $invoice->payment_method,
                'paid_at' => $now,
                // Food already served is not put back into stock.
                'stock_deducted_at' => $now,
                'shift_id' => Shift::openShift()->where('tenant_id', $invoice->tenant_id)->latest('opened_at')->value('id'),
                'reversal_of_order_id' => $invoice->id,
            ]);

            $batchId = (string) Str::uuid();
            foreach ($invoice->items as $item) {
                $reversal->items()->create([
                    'menu_item_id' => $item->menu_item_id,
                    'name' => $item->name,
                    'weight' => $item->weight,
                    'unit_price' => $item->unit_price,
                    'quantity' => -1 * $item->quantity,
                    'subtotal' => -1 * (float) $item->subtotal,
                    'batch_id' => $batchId,
                    // Never a kitchen ticket.
                    'collected_at' => $now,
                ]);
            }

            $invoice->update([
                'reversed_at' => $now,
                'reversed_by_user_id' => $user->id,
                'reversal_reason' => $reason,
            ]);

            return $reversal;
        });

        $this->audit->log('invoice.reversed', $invoice, [
            'reason' => $reason,
            'reversal_order_id' => $reversal->id,
            'reversal_invoice_number' => $reversal->invoice_number,
        ]);

        return $reversal;
    }
}
