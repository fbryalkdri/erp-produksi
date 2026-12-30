<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Documents opened from a sales order page (work order, invoice, payment) send `return_to=order` and `order_id`
 * with their forms, so saving keeps the user on the document inside the order and deleting goes back to the order.
 */
trait ReturnsToOrder
{
    protected function returnToOrder(Request $request, string $status, bool $stay = false, string $anchor = ''): ?RedirectResponse
    {
        $order = $request->integer('order_id');
        if ($request->input('return_to') !== 'order' || $order < 1) {
            return null;
        }

        return ($stay ? back() : redirect()->to(route('sales-orders.show', $order).$anchor))->with('status', $status);
    }
}
