<?php

namespace App\Http\Requests;

/**
 * Edit Bank: the add form's rules for the fields the edit form has. The holder of the account and
 * its opening balance are set once, on the add form.
 */
class BankUpdateRequest extends BankRequest
{
    public function rules(): array
    {
        return array_diff_key(parent::rules(), array_flip(['bank_holder', 'banker_id', 'credit']));
    }
}
