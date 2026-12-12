<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace LinkRobins\Support\Tests\unit;

use Flarum\Settings\SettingsRepositoryInterface;
use LinkRobins\Support\Knowledge\SensitiveTopics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SensitiveTopicsTest extends TestCase
{
    private function topics(array $settings = []): SensitiveTopics
    {
        $repo = new class($settings) implements SettingsRepositoryInterface {
            public function __construct(private array $data)
            {
            }

            public function all(): array
            {
                return $this->data;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->data[$key] ?? $default;
            }

            public function set(string $key, mixed $value): void
            {
                $this->data[$key] = $value;
            }

            public function delete(string $keyLike): void
            {
                unset($this->data[$keyLike]);
            }
        };

        return new SensitiveTopics($repo);
    }

    public static function defaults(): array
    {
        return [
            'payments' => ['I want a refund'],
            'card' => ['is my credit card safe'],
            'security' => ['how do I reset my password'],
            'two factor' => ['I lost my 2FA device'],
            'account change' => ['how do I change my email address'],
            'account removal' => ['delete my account'],
            'personal data' => ['can I get a data export'],
        ];
    }

    #[Test]
    #[DataProvider('defaults')]
    public function every_group_is_on_by_default(string $question): void
    {
        $this->assertTrue($this->topics()->matches($question));
    }

    #[Test]
    public function an_ordinary_question_is_not_sensitive(): void
    {
        $this->assertFalse($this->topics()->matches('how do I post a reply'));
    }

    #[Test]
    public function a_switch_turns_one_group_off_and_leaves_the_others(): void
    {
        $topics = $this->topics(['linkrobins-support.chat_sensitive_payments' => '0']);

        $this->assertFalse($topics->matches('I want a refund'));
        $this->assertTrue($topics->matches('how do I reset my password'));
        $this->assertTrue($topics->matches('delete my account'));

        $topics = $this->topics(['linkrobins-support.chat_sensitive_security' => '', 'linkrobins-support.chat_sensitive_account' => '0']);
        $this->assertFalse($topics->matches('how do I reset my password'));
        $this->assertFalse($topics->matches('delete my account'));
        $this->assertTrue($topics->matches('I want a refund'));
    }

    #[Test]
    public function extra_words_match_whole_words_in_any_case(): void
    {
        $topics = $this->topics(['linkrobins-support.chat_sensitive_extra' => "visa\n  Tax   Invoice \n\nlawyer"]);

        $this->assertTrue($topics->matches('Is a VISA accepted here'));
        $this->assertTrue($topics->matches('where is my tax invoice'));
        $this->assertTrue($topics->matches('my lawyer asked'));
        $this->assertFalse($topics->matches('a visage cream'), 'whole words only');
        $this->assertFalse($topics->matches('the lawyers guild'), 'whole words only');
        $this->assertFalse($topics->matches('how do I post a reply'));
    }

    #[Test]
    public function extra_words_still_work_with_every_group_switched_off(): void
    {
        $topics = $this->topics([
            'linkrobins-support.chat_sensitive_payments' => '0',
            'linkrobins-support.chat_sensitive_security' => '0',
            'linkrobins-support.chat_sensitive_account' => '0',
            'linkrobins-support.chat_sensitive_extra' => 'warranty',
        ]);

        $this->assertFalse($topics->matches('I want a refund'));
        $this->assertTrue($topics->matches('what is the warranty'));
    }

    #[Test]
    public function extra_words_are_text_not_patterns(): void
    {
        $topics = $this->topics(['linkrobins-support.chat_sensitive_extra' => "a.c\n(unclosed\n/\n.*"]);

        $this->assertTrue($topics->matches('is a.c fine'));
        $this->assertFalse($topics->matches('abc'), 'the dot is a dot');
        $this->assertTrue($topics->matches('what about (unclosed brackets'));
        $this->assertFalse($topics->matches('anything at all'), '".*" does not match everything');
    }

    #[Test]
    public function the_list_is_bounded(): void
    {
        $lines = [];
        for ($i = 0; $i < 150; $i++) {
            $lines[] = 'word' . $i;
        }
        $lines[] = str_repeat('x', 300);

        $terms = $this->topics(['linkrobins-support.chat_sensitive_extra' => implode("\n", $lines)])->extraTerms();

        $this->assertCount(SensitiveTopics::MAX_EXTRA, $terms);
        $this->assertNotContains(str_repeat('x', 300), $terms);
    }
}
