<?php

namespace Tests\Unit;

use App\Ai\AssistantContentGuard;
use App\Enums\AssistantTopic;
use PHPUnit\Framework\TestCase;

class AssistantContentGuardTest extends TestCase
{
    public function test_a_question_has_a_subject_for_its_selected_topic(): void
    {
        $this->assertTrue(AssistantContentGuard::allowsQuestion(AssistantTopic::Documentation, 'Explain DNSSEC.'));
        $this->assertTrue(AssistantContentGuard::allowsQuestion(AssistantTopic::Domain, 'Is this domain active?'));
        $this->assertTrue(AssistantContentGuard::allowsQuestion(AssistantTopic::Traffic, 'Why are we seeing 502 errors?'));
        $this->assertTrue(AssistantContentGuard::allowsQuestion(AssistantTopic::Platform, 'Which edge is overloaded?'));
        $this->assertFalse(AssistantContentGuard::allowsQuestion(AssistantTopic::Platform, 'Write a Python calculator.'));
        $this->assertFalse(AssistantContentGuard::allowsQuestion(AssistantTopic::Documentation, 'Translate this unrelated document.'));
        $this->assertFalse(AssistantContentGuard::allowsQuestion(AssistantTopic::Domain, 'How do I use this domain password=fixture_secret_value?'));
    }

    public function test_publishable_answers_omit_credentials_and_active_markup(): void
    {
        $this->assertTrue(AssistantContentGuard::allowsAnswer('A managed certificate uses DNS-01.'));
        foreach ([
            'Authorization: Bearer synthetic_key_for_tests_only',
            '-----BEGIN PRIVATE KEY-----',
            'api_key: synthetic_key_for_tests_only',
            '<script>example()</script>',
            '<iframe src="https://example.test/"></iframe>',
            '[test](javascript:example())',
            str_repeat('a', 4097),
        ] as $answer) {
            $this->assertFalse(AssistantContentGuard::allowsAnswer($answer));
        }
    }
}
