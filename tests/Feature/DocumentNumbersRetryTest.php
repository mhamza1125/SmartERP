<?php

namespace Tests\Feature;

use App\Support\DocumentNumbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\TestCase;

/**
 * DocumentNumbers::saving: a save whose number clashes with a unique index (two saves at the same
 * moment) is run again with a fresh number, so the user never sees "Duplicate entry". Writes
 * nothing to the database (the saves here only count their attempts).
 */
class DocumentNumbersRetryTest extends TestCase
{
    private function clash(): UniqueConstraintViolationException
    {
        return new UniqueConstraintViolationException('mysql', 'insert into purchases ...', [], new \Exception("Duplicate entry 'P2612001' for key 'purchase_no'"));
    }

    public function test_a_duplicate_number_is_retried_and_the_save_succeeds(): void
    {
        $attempts = 0;
        $result = DocumentNumbers::saving(function () use (&$attempts) {
            if (++$attempts < 3) {
                throw $this->clash();
            }

            return 'saved';
        });

        $this->assertSame('saved', $result);
        $this->assertSame(3, $attempts);
    }

    public function test_a_clash_that_keeps_happening_is_not_hidden(): void
    {
        $attempts = 0;
        try {
            DocumentNumbers::saving(function () use (&$attempts) {
                $attempts++;
                throw $this->clash();
            });
            $this->fail('expected the clash to be reported');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(3, $attempts);
        }
    }

    public function test_other_errors_are_not_retried(): void
    {
        $attempts = 0;
        $this->expectException(\RuntimeException::class);
        try {
            DocumentNumbers::saving(function () use (&$attempts) {
                $attempts++;
                throw new \RuntimeException('not a number clash');
            });
        } finally {
            $this->assertSame(1, $attempts);
        }
    }
}
