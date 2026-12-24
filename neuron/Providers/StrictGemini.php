<?php

namespace PerfexChat\Neuron\Providers;

use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\Gemini\MessageMapper as GeminiMessageMapper;
use NeuronAI\Providers\MessageMapperInterface;

/**
 * Gemini, carrying each function call's thought signature back to the model.
 *
 * Gemini 3 returns a `thoughtSignature` alongside every `functionCall` part
 * and requires it back when that turn is replayed, which is exactly what the
 * tool loop does: call the tool, then resend the call plus its result so the
 * model can read the answer. The library drops the signature on the way in
 * and never writes it on the way out, so the second request fails with
 * 400 "Function call is missing a thought_signature in functionCall parts".
 *
 * Signatures are held on the message itself, so they live exactly as long as
 * the turn that produced them - nothing extra is stored or replayed later.
 */
class StrictGemini extends Gemini
{
    /** Metadata key holding [tool name => signature] for one assistant turn. */
    private const SIGNATURE_KEY = 'gemini_thought_signatures';

    protected function createToolCallMessage(array $message): Message
    {
        $result = parent::createToolCallMessage($message);

        $signatures = [];

        foreach ($message['parts'] ?? [] as $part) {
            if (isset($part['functionCall']['name'], $part['thoughtSignature'])) {
                $signatures[$part['functionCall']['name']] = $part['thoughtSignature'];
            }
        }

        if ($signatures !== []) {
            $result->addMetadata(self::SIGNATURE_KEY, $signatures);
        }

        return $result;
    }

    public function messageMapper(): MessageMapperInterface
    {
        return new class () extends GeminiMessageMapper {
            protected function mapToolCall(ToolCallMessage $message): void
            {
                parent::mapToolCall($message);

                // Message has no metadata getter; jsonSerialize() merges the
                // bag into its payload, which is the only way to read it.
                $signatures = $message->jsonSerialize()['gemini_thought_signatures'] ?? [];

                if (!is_array($signatures) || $signatures === []) {
                    return;
                }

                $index = array_key_last($this->mapping);

                foreach ($this->mapping[$index]['parts'] as $position => $part) {
                    $name = $part['functionCall']['name'] ?? null;

                    if ($name !== null && isset($signatures[$name])) {
                        $this->mapping[$index]['parts'][$position]['thought_signature'] = $signatures[$name];
                    }
                }
            }
        };
    }
}
