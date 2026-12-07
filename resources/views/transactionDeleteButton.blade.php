{{--
  Delete button on a transaction's view page (same check and dialog as the listings' button,
  transactionViewButton). Params: $transaction (array with transaction_id, transaction_type),
  $return (list route to open after the delete: ePayment, vPayment, cPayment, oPayment, expense,
  generalVoucher or transaction; see TransactionController::destroy).
--}}
@can('delete', App\Models\Transaction::class)
  @include('deleteButton', [
    'url' => route('transaction.destroy', ['id' => $transaction['transaction_id'], 'return' => $return ?? 'transaction']),
    'check' => route('transaction.deleteCheck', $transaction['transaction_id']),
    'label' => transactionLabel($transaction['transaction_type']) . ' #' . $transaction['transaction_id'],
    'class' => 'btn btn-danger',
    'text' => '<i class="fas fa-trash"></i> Delete',
  ])
@endcan
