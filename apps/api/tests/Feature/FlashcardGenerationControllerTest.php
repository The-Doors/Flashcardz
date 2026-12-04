<?php

namespace Tests\Feature;

use App\Jobs\GenerateFlashcards;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PostgresTestCase;
use ZipArchive;

class FlashcardGenerationControllerTest extends PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->resetDatabase();
        Http::preventStrayRequests();
    }

    public function test_returns_401_without_authentication(): void
    {
        Queue::fake();

        $this->postJson('/api/flashcards/generate', ['notes' => 'Cells are the basic unit of life.'])->assertUnauthorized();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('app.job_statuses', 0);
    }

    public function test_pasted_notes_queue_a_generation_job_owned_by_the_current_user(): void
    {
        $owner = $this->createUser();
        Queue::fake([GenerateFlashcards::class]);

        $response = $this->actingAs($owner)->postJson('/api/flashcards/generate', [
            'notes' => "  Cells are the   basic unit of life.\r\n\r\n\r\n\r\nDNA lives in the nucleus.  ",
            'name' => 'Biology 101', 'user_id' => $this->createUser()->id, 'status' => 'completed',
        ])->assertAccepted()->assertJsonPath('type', 'ai_generation')->assertJsonPath('status', 'queued')
            ->assertJsonPath('user_id', $owner->id)->assertJsonPath('deck_id', null);

        $response->assertHeader('Location', url('/api/jobs/'.$response->json('id')));
        Queue::assertPushed(GenerateFlashcards::class, fn (GenerateFlashcards $job): bool => $job->jobStatusId === $response->json('id')
            && $job->material === "Cells are the basic unit of life.\n\nDNA lives in the nucleus." && $job->name === 'Biology 101');
        $this->assertDatabaseCount('app.decks', 0);
        Http::assertNothingSent();
    }

    public function test_pptx_uploads_extract_slide_text_speaker_notes_and_red_text_in_slide_order(): void
    {
        Queue::fake([GenerateFlashcards::class]);

        $this->actingAs($this->createUser())->post('/api/flashcards/generate', ['file' => $this->pptx()], ['Accept' => 'application/json'])
            ->assertAccepted();

        Queue::assertPushed(GenerateFlashcards::class, fn (GenerateFlashcards $job): bool => $job->material
            === "Slide 2:\nThe Cell\nBasic unit of life\nSpeaker notes:\nMention prokaryotes\nRed text:\n- unit of life\n- prokaryotes"
            ."\n\nSlide 10:\nMitochondria produce ATP via oxidative phosphorylation\nRed text:\n- ATP\n- oxidative phosphorylation" && $job->name === null);
    }

    public function test_pdf_uploads_list_red_text_per_page_and_text_uploads_are_extracted(): void
    {
        Queue::fake([GenerateFlashcards::class]);
        $user = $this->createUser();

        $this->actingAs($user)->post('/api/flashcards/generate', [
            'file' => new UploadedFile(base_path('tests/Fixtures/lecture.pdf'), 'lecture.pdf', 'application/pdf', null, true),
        ], ['Accept' => 'application/json'])->assertAccepted();
        $this->actingAs($user)->post('/api/flashcards/generate', [
            'file' => UploadedFile::fake()->createWithContent('notes.md', "# Osmosis\n\nWater moves across membranes."),
        ], ['Accept' => 'application/json'])->assertAccepted();

        Queue::assertPushed(GenerateFlashcards::class, fn (GenerateFlashcards $job): bool => $job->material
            === "Page 1:\nMitochondria produce ATP\nCellular respiration\nhappens in the matrix\nRed text:\n- Cellular respiration"
            ."\n\nPage 2:\nRibosomes make proteins\nNot red: (1 0 0 rg)\nCodons\nTranslation\nBlue aside\nRed text:\n- Translation");
        Queue::assertPushed(GenerateFlashcards::class, fn (GenerateFlashcards $job): bool => $job->material === "# Osmosis\n\nWater moves across membranes.");
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_material_returns_422_without_queuing(callable $payload, string $field, string $message): void
    {
        Queue::fake();

        $this->actingAs($this->createUser())->post('/api/flashcards/generate', $payload(), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('app.job_statuses', 0);
    }

    public static function invalidPayloads(): array
    {
        return [
            'missing' => [fn (): array => [], 'notes', 'Paste your notes or upload a file.'],
            'both' => [fn (): array => ['notes' => 'Cells', 'file' => UploadedFile::fake()->createWithContent('a.txt', 'Cells')], 'notes', 'Paste notes or upload a file, not both.'],
            'unsupported file type' => [fn (): array => ['file' => UploadedFile::fake()->createWithContent('slides.key', 'Cells')], 'file', 'Upload a text, Markdown, PDF, or PowerPoint (.pptx) file.'],
            'corrupt pdf' => [fn (): array => ['file' => UploadedFile::fake()->createWithContent('slides.pdf', 'not a pdf')], 'file', 'The file could not be read.'],
            'corrupt pptx' => [fn (): array => ['file' => UploadedFile::fake()->createWithContent('slides.pptx', 'not a zip')], 'file', 'The file could not be read.'],
            'whitespace only' => [fn (): array => ['file' => UploadedFile::fake()->createWithContent('notes.txt', " \n\t ")], 'file', 'No text was found in the material.'],
            'too long' => [fn (): array => ['file' => UploadedFile::fake()->createWithContent('notes.txt', str_repeat('a', 48001))], 'file', 'The material is too long.'],
            'name too long' => [fn (): array => ['notes' => 'Cells', 'name' => str_repeat('a', 256)], 'name', 'The name field must not be greater than 255 characters.'],
        ];
    }

    private function pptx(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pptx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $slide = fn (string $body): string => '<?xml version="1.0"?><p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree>'.$body.'</p:spTree></p:cSld></p:sld>';
        $red = fn (string $text, string $fill = '<a:srgbClr val="C00000"/>'): string => '<a:r><a:rPr><a:solidFill>'.$fill.'</a:solidFill></a:rPr><a:t>'.$text.'</a:t></a:r>';
        $zip->addFromString('ppt/theme/theme1.xml', '<?xml version="1.0"?><a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:themeElements><a:clrScheme name="Test"><a:dk1><a:sysClr val="windowText" lastClr="000000"/></a:dk1><a:accent1><a:srgbClr val="4472C4"/></a:accent1><a:accent2><a:srgbClr val="E00000"/></a:accent2></a:clrScheme></a:themeElements></a:theme>');
        $zip->addFromString('ppt/slides/slide10.xml', $slide('<p:sp><p:txBody><a:p><a:r><a:t>Mito</a:t></a:r><a:r><a:t>chondria produce </a:t></a:r>'.$red('ATP')
            .'<a:r><a:rPr><a:solidFill><a:schemeClr val="accent1"/></a:solidFill></a:rPr><a:t> via </a:t></a:r>'.$red('oxidative ', '<a:schemeClr val="accent2"/>').$red('phosphorylation', '<a:prstClr val="red"/>').'</a:p></p:txBody></p:sp>'));
        $zip->addFromString('ppt/slides/slide2.xml', $slide('<p:sp><p:txBody><a:p><a:r><a:t>The Cell</a:t></a:r></a:p><a:p><a:r><a:rPr><a:solidFill><a:srgbClr val="FF8000"/></a:solidFill></a:rPr><a:t>Basic </a:t></a:r>'.$red('unit of life').'</a:p></p:txBody></p:sp>'));
        $zip->addFromString('ppt/slides/_rels/slide2.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/notesSlide" Target="../notesSlides/notesSlide7.xml"/></Relationships>');
        $zip->addFromString('ppt/notesSlides/notesSlide7.xml', '<?xml version="1.0"?><p:notes xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree><p:sp><p:nvSpPr><p:nvPr><p:ph type="sldNum"/></p:nvPr></p:nvSpPr><p:txBody><a:p><a:r><a:t>2</a:t></a:r></a:p></p:txBody></p:sp><p:sp><p:nvSpPr><p:nvPr><p:ph type="body"/></p:nvPr></p:nvSpPr><p:txBody><a:p><a:r><a:t>Mention </a:t></a:r><a:r><a:rPr><a:highlight><a:srgbClr val="FF0000"/></a:highlight></a:rPr><a:t>prokaryotes</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:notes>');
        $zip->close();

        return new UploadedFile($path, 'lecture.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', null, true);
    }
}
