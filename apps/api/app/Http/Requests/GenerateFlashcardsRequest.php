<?php

namespace App\Http\Requests;

use App\Models\Deck;
use App\Services\FlashcardGeneration\ExtractStudyMaterial;
use App\Services\FlashcardGeneration\FlashcardGenerationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

class GenerateFlashcardsRequest extends FormRequest
{
    private ?string $material = null;

    public function authorize(): bool
    {
        return $this->user()->can('create', Deck::class);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'required_without:file', 'prohibits:file', 'max:'.ExtractStudyMaterial::MAX_CHARACTERS],
            /** Lecture slides or notes: .txt, .md, .pdf, or .pptx, up to 20 MB. */
            'file' => ['nullable', 'file', 'required_without:notes', 'extensions:txt,md,pdf,pptx', 'max:20480'],
            'name' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'notes.required_without' => 'Paste your notes or upload a file.',
            'file.required_without' => 'Paste your notes or upload a file.',
            'notes.prohibits' => 'Paste notes or upload a file, not both.',
            'file.extensions' => 'Upload a text, Markdown, PDF, or PowerPoint (.pptx) file.',
            'notes.max' => 'Notes can be at most :max characters.',
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(ExtractStudyMaterial $extractor): array
    {
        return [function (Validator $validator) use ($extractor): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $file = $this->file('file');

            try {
                $this->material = $file instanceof UploadedFile
                    ? $extractor->fromFile($file) : $extractor->fromNotes((string) $this->input('notes'));
            } catch (FlashcardGenerationException $exception) {
                $validator->errors()->add($file instanceof UploadedFile ? 'file' : 'notes', $exception->getMessage());
            }
        }];
    }

    /** The study material's extracted, normalized text. */
    public function material(): string
    {
        return (string) $this->material;
    }
}
