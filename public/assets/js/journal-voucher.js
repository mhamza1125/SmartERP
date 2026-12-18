// Journal voucher form (journalVoucherForm.blade.php): line rows, running totals, and no submit
// until total debit = total credit. The server checks the same rules (JournalVoucherRequest).
$(document).ready(function () {
    var $form = $('#journalVoucherForm');
    if (!$form.length) {
        return;
    }
    var $body = $('#jvLines tbody');
    var template = document.getElementById('jvLineTemplate');
    var nextIndex = 0;

    function field($row, name) {
        return $row.find('[data-field="' + name + '"]');
    }

    // An empty box counts as 0 (erpNumber gives NaN, which would spoil the totals)
    function amount($row, name) {
        return erpNumber(field($row, name).val()) || 0;
    }

    function addLine(values) {
        var index = nextIndex++;
        var $row = $(template.content.cloneNode(true)).children('tr');
        $row.find('[data-field]').each(function () {
            var name = $(this).data('field');
            var value = values ? values[name] : null;
            $(this).attr('name', 'lines[' + index + '][' + name + ']');
            if (value !== null && value !== undefined) {
                $(this).val(value);
            }
        });
        $body.append($row);
        field($row, 'account').select2({ width: '100%' });
        showCurrency($row);
    }

    // Customer accounts also need the amount in the customer's own currency
    function showCurrency($row) {
        var currency = field($row, 'account').find('option:selected').data('currency');
        $row.find('.jv-currency').toggle(!!currency).find('.input-group-text').text(currency || '');
        field($row, 'cc_amount').prop('required', !!currency);
        if (!currency) {
            field($row, 'cc_amount').val('');
        }
    }

    function totals() {
        var debit = 0, credit = 0;
        $body.children('tr').each(function () {
            debit += amount($(this), 'debit');
            credit += amount($(this), 'credit');
        });
        debit = erpRound2(debit);
        credit = erpRound2(credit);
        var difference = erpRound2(debit - credit);
        $('#jvDebitTotal').text(erpMoney(debit));
        $('#jvCreditTotal').text(erpMoney(credit));
        $('#jvDifference').text(erpMoney(Math.abs(difference)))
            .toggleClass('text-danger', difference !== 0).toggleClass('text-success', difference === 0 && debit > 0);

        return { debit: debit, credit: credit, difference: difference };
    }

    // The first problem found, or '' when the voucher can be saved
    function problem() {
        var $rows = $body.children('tr');
        if ($rows.length < 2) {
            return 'A journal voucher needs at least two lines.';
        }
        var message = '';
        $rows.each(function (i) {
            var debit = amount($(this), 'debit');
            var credit = amount($(this), 'credit');
            if (!field($(this), 'account').val()) {
                message = 'Line ' + (i + 1) + ': select an account.';
            } else if ((debit > 0) === (credit > 0)) {
                message = 'Line ' + (i + 1) + ': enter either a debit or a credit amount.';
            } else if (field($(this), 'cc_amount').prop('required') && amount($(this), 'cc_amount') <= 0) {
                message = 'Line ' + (i + 1) + ": enter the amount in the customer's currency.";
            }
            return message === '';
        });
        if (message) {
            return message;
        }
        var sum = totals();

        return sum.difference === 0 ? '' : 'Total debit (' + erpMoney(sum.debit) + ') must equal total credit (' + erpMoney(sum.credit) + ').';
    }

    $('#jvAddLine').on('click', function () {
        addLine(null);
    });
    $body.on('click', '.jv-remove', function () {
        $(this).closest('tr').remove();
        totals();
    });
    $body.on('change', '[data-field="account"]', function () {
        showCurrency($(this).closest('tr'));
    });
    // A line is either a debit or a credit: typing one clears the other
    $body.on('input', '[data-field="debit"], [data-field="credit"]', function () {
        if (erpNumber($(this).val()) > 0) {
            field($(this).closest('tr'), $(this).data('field') === 'debit' ? 'credit' : 'debit').val('');
        }
        totals();
    });
    $form.on('submit', function (e) {
        var message = problem();
        if (message) {
            e.preventDefault();
            e.stopImmediatePropagation();
            alert(message);
        }
    });

    ($form.data('rows') || []).forEach(addLine);
    totals();
});
