<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Optional image / file boxes stay optional: a form saves with nothing chosen, and a chosen
 * file is still type-checked. A form without enctype="multipart/form-data" sends the file box
 * as an empty text field ("image[]="), which reaches validation as image.0 = null and fails
 * "must be a file" even though nothing was chosen (Add Material, fixed 2026-12-02).
 */
class OptionalUploadTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<int, string> files written under public/resources/material by this test */
    private array $stored = [];

    protected function tearDown(): void
    {
        foreach ($this->stored as $name) {
            File::delete(public_path('resources/material/'.$name));
        }
        parent::tearDown();
    }

    public function test_every_form_with_a_file_box_is_sent_as_multipart(): void
    {
        $missing = [];
        foreach (File::allFiles(resource_path('views')) as $view) {
            if (! str_ends_with($view->getFilename(), '.blade.php')) {
                continue;
            }
            // Blade echoes go first: "$company->id" inside a tag would end [^>]* early.
            $html = preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', 'x', $view->getContents());
            preg_match_all('/<form\b([^>]*)>(.*?)<\/form>/is', $html, $forms, PREG_SET_ORDER);
            foreach ($forms as [, $attributes, $body]) {
                if (preg_match('/type=["\']file["\']/i', $body)
                    && ! preg_match('/enctype=["\']multipart\/form-data["\']/i', $attributes)) {
                    $missing[] = $view->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $missing, 'Forms with a file box but no enctype="multipart/form-data"');
    }

    /** @return array<string, mixed> */
    private function materialFields(): array
    {
        $existing = Material::firstOrFail();

        return [
            'material_no' => 'ZZ-UPL-'.uniqid(), 'name' => 'Optional upload test',
            'material_type_id' => $existing->material_type_id, 'vendor_id' => $existing->vendor_id,
            'unit_id' => $existing->unit_id, 'quantity' => 0,
        ];
    }

    private function png(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        ob_start();
        imagepng(imagecreatetruecolor(4, 4));
        file_put_contents($path, ob_get_clean());

        return new UploadedFile($path, 'photo.png', null, null, true);
    }

    public function test_material_saves_without_an_image(): void
    {
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
        $images = DB::table('images')->count();

        $this->post(route('material.store'), $this->materialFields())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame($images, DB::table('images')->count());
    }

    public function test_material_saves_a_chosen_image(): void
    {
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
        $fields = $this->materialFields();

        $this->post(route('material.store'), $fields + ['image' => [$this->png()]])
            ->assertSessionHasNoErrors();

        $id = Material::max('material_id'); // the number is assigned on save, not taken from the form
        $row = DB::table('images')->where('table_name', 'materials')->where('table_id', $id)->first();
        $this->assertNotNull($row, 'image row saved');
        $this->stored[] = $row->image;
        $this->assertFileExists(public_path('resources/material/'.$row->image));
    }

    public function test_material_still_refuses_a_wrong_file_type(): void
    {
        $this->actingAs(User::where('role_id', User::ROLE_ADMIN)->firstOrFail());
        $fields = $this->materialFields();

        $this->post(route('material.store'), $fields + ['image' => [UploadedFile::fake()->create('notes.pdf', 10)]])
            ->assertSessionHasErrors('image.0');

        $this->assertFalse(Material::where('material_no', $fields['material_no'])->exists());
    }
}
