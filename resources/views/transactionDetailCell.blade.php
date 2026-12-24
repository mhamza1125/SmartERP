{{--
  "Transaction" and "Transaction Type" cells, as on the Transactions page: what the entry was for
  (party, purchase / slip / cheque no) from TransactionRepository::describe(). Needs $item, $details.
  Printed / exported as one line (data-export).
--}}
@php $info = $details[$item->transaction_id] ?? null; @endphp
<td data-export="{{ $info->narration ?? transactionLabel($item->transaction_to) }}">
  {{ transactionLabel($item->transaction_to) }}
  @if($info && $info->party) <br>{{ $info->party }} @endif
  @if($info && $info->summary) <br><small class="text-muted">{{ $info->summary }}</small> @endif
</td>
<td>{{ $info->type ?? transactionLabel($item->transaction_type) }}</td>
