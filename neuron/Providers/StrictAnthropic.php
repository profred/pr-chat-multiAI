<?php

namespace PerfexChat\Neuron\Providers;

use NeuronAI\Providers\Anthropic\Anthropic;
use NeuronAI\Providers\Anthropic\MessageMapper as AnthropicMessageMapper;
use NeuronAI\Providers\MessageMapperInterface;

/**
 * Anthropic, with every message stripped down to what its API accepts.
 *
 * NeuronAI's Message::jsonSerialize() merges the message's whole metadata bag
 * into the payload, and the vendor's Anthropic mapper only removes a few known
 * keys. This module stores its own metadata on messages - chatbot_message_id
 * and whatever else a row carries - so those keys reached the API and it
 * answered 400 "Extra inputs are not permitted". OpenAI and Gemini tolerate
 * the same payload, which is why the fault only appeared on Claude.
 *
 * The Messages API takes exactly `role` and `content` per message, so the fix
 * is a whitelist rather than a list of keys to remove: metadata added to the
 * module later cannot reintroduce the bug.
 */
class StrictAnthropic extends Anthropic
{
    public function messageMapper(): MessageMapperInterface
    {
        return new class () extends AnthropicMessageMapper {
            public function map(array $messages): array
            {
                return array_map(
                    fn (array $message): array => [
                        'role'    => $message['role'] ?? null,
                        'content' => $message['content'] ?? null,
                    ],
                    parent::map($messages)
                );
            }
        };
    }
}
