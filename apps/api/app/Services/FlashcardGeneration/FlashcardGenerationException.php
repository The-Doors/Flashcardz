<?php

namespace App\Services\FlashcardGeneration;

use RuntimeException;

class FlashcardGenerationException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct(match ($errorCode) {
            'unreadable_document' => 'The file could not be read. Upload a text, Markdown, PDF, or PowerPoint (.pptx) file.',
            'no_text_found' => 'No text was found in the material. Scanned slides need to be converted to text first.',
            'material_too_long' => 'The material is too long. Split it into smaller parts and generate each one separately.',
            'ai_configuration_error' => 'The AI generation service is not configured correctly.',
            'ai_request_failed' => 'Could not reach the AI service. Please try again later.',
            'invalid_ai_response' => 'The AI returned flashcards in an unexpected format. Please try again.',
            'no_cards_generated' => 'The AI did not generate any flashcards from this material.',
            default => 'The AI service could not complete the request. Please try again later.',
        });
    }
}
