<?php

namespace Tests\Unit;

use App\Enums\DraftLanguage;
use App\Models\JobPosting;
use App\Support\AdvertLanguage;
use PHPUnit\Framework\TestCase;

class AdvertLanguageTest extends TestCase
{
    private const string PORTUGUESE = 'Procuramos uma pessoa para a equipa de produto, com experiência em Laravel e gosto por trabalhar com outros.';

    private const string ENGLISH = 'We are looking for a developer to join our team and work with you on the product.';

    public function test_the_words_of_the_advert_decide(): void
    {
        $this->assertLanguage(DraftLanguage::Portuguese, self::PORTUGUESE, null);
        $this->assertLanguage(DraftLanguage::English, self::ENGLISH, null);

        // Portuguese sites declare their own language for adverts in English.
        $this->assertLanguage(DraftLanguage::English, self::ENGLISH, 'pt');
    }

    public function test_an_unclear_text_uses_what_the_page_declares(): void
    {
        $this->assertLanguage(DraftLanguage::Portuguese, 'PHP, Laravel, Vue', 'pt');
        $this->assertLanguage(DraftLanguage::English, 'PHP, Laravel, Vue', 'en');
        $this->assertLanguage(DraftLanguage::English, 'PHP, Laravel, Vue', 'de');
        $this->assertLanguage(DraftLanguage::Portuguese, 'PHP, Laravel, Vue', null);
    }

    private function assertLanguage(DraftLanguage $expected, string $text, ?string $declared): void
    {
        $this->assertSame($expected, AdvertLanguage::of(new JobPosting(['description' => $text, 'language' => $declared])));
    }
}
