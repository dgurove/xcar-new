<?php

namespace Tests\Unit;

use App\Billing\Jobs\ReadCard;
use App\Billing\Requisites\CardText;
use App\Billing\Requisites\Checksum;
use PHPUnit\Framework\TestCase;

/**
 * Карточка организации (30.11.2026): числа — по ключу, а не по подписи (OCR портит «ИНН» в «HHH»), чужие числа (ОКПО, ИНН банка,
 * телефон, имя файла) и подразделение не берутся. Молчаливая и дорогая ошибка — чужой счёт или ИНН в счёте покупателю.
 */
class CardTextTest extends TestCase
{
    public function test_checksums(): void
    {
        $this->assertTrue(Checksum::inn('9723098379'));
        $this->assertFalse(Checksum::inn('9723098879'));
        $this->assertTrue(Checksum::inn('500100732259'));
        $this->assertTrue(Checksum::ogrn('1207700087528'));
        $this->assertTrue(Checksum::ogrn('304500116000157'));
        $this->assertTrue(Checksum::account('40702810101050003538', '044525411'));
        $this->assertFalse(Checksum::account('40702810101050003539', '044525411'));
        $this->assertTrue(Checksum::corr('30101810145250000411', '044525411'));
    }

    public function test_ocr_screenshot_with_branch(): void
    {
        $r = CardText::parse((string) file_get_contents(__DIR__.'/fixtures/card-ocr-perspektiva.txt'));
        $f = $r['fields'];
        $this->assertSame('9723098379', $f['inn']);
        $this->assertSame('1207700087528', $f['ogrn']);
        // КПП организации, а не обособленного подразделения (503245001).
        $this->assertSame('772701001', $f['kpp']);
        $this->assertSame('044525411', $f['bik']);
        $this->assertSame('40702810101050003538', $f['account']);
        $this->assertSame('30101810145250000411', $f['corr_account']);
        $this->assertSame('ООО «ТО «ПЕРСПЕКТИВА»»', $f['name']);
        $this->assertSame('117246, г. Москва, ул. Херсонская, д.20, корп.3, пом.1, комн.8', $f['legal_address']);
        $this->assertSame('Липатов Николай Александрович', $f['director']);
        $this->assertEqualsCanonicalizing(['inn', 'ogrn', 'account', 'corr_account'], $r['checked']);
    }

    public function test_pdf_lines_with_colons_and_foreign_numbers(): void
    {
        $text = <<<'TXT'
        Карточка предприятия
        Полное наименование: Общество с ограниченной ответственностью «Ромашка»
        Сокращенное наименование: ООО "Ромашка"
        Юридический адрес: 123100, г. Москва, Пресненская наб., д. 12, офис 5
        ИНН: 9723098379
        КПП: 772701001
        ОГРН: 1207700087528
        ОКПО: 43578063
        ОКВЭД: 45.11
        Телефон: 89155467933
        Р/с: 4070 2810 1010 5000 3538
        Банк: ПАО Банк ВТБ
        ИНН банка: 7702070139
        БИК: 044525411
        К/с: 30101810145250000411
        Генеральный директор: Иванов Иван Иванович
        TXT;
        $f = CardText::parse($text)['fields'];
        $this->assertSame('9723098379', $f['inn']);
        $this->assertSame('ООО «Ромашка»', $f['name']);
        $this->assertSame('40702810101050003538', $f['account']);
        $this->assertSame('123100, г. Москва, Пресненская наб., д. 12, офис 5', $f['legal_address']);
        $this->assertSame('Иванов Иван Иванович', $f['director']);
        $this->assertSame('ПАО Банк ВТБ', $f['bank_name']);
    }

    public function test_word_table_cells(): void
    {
        $text = "Наименование | ИП Петров Пётр Петрович\nИНН | 500100732259\nОГРНИП | 304500116000157\nАдрес регистрации | 142000, Московская обл., г. Домодедово, ул. Советская, д. 1\nРасчетный счет | 40802810340000004750\nБИК | 044525225\n";
        $f = CardText::parse($text)['fields'];
        $this->assertSame('500100732259', $f['inn']);
        $this->assertSame('304500116000157', $f['ogrn']);
        $this->assertSame('ИП Петров Пётр Петрович', $f['name']);
        $this->assertSame('044525225', $f['bik']);
        $this->assertArrayNotHasKey('kpp', $f);
        // Ключ счёта с этим БИК не сходится — счёт не пишем, а не пишем чужой.
        $this->assertArrayNotHasKey('account', $f);
    }

    /**
     * Таблица OCR (04.12.2026, ИП Мирзаев): подписи строкой, числа строкой ниже. «ОКПО» в строке подписей не выбрасывает ИНН и
     * ОГРНИП, а ИНН и КПП из строки «Расчетный счет | ИНН | КПП» — банка, не ИП.
     */
    public function test_ocr_table_headers_and_bank_inn(): void
    {
        $f = CardText::parse((string) file_get_contents(__DIR__.'/fixtures/card-ocr-mirzaev.txt'))['fields'];
        $this->assertSame('052206352770', $f['inn']);
        $this->assertSame('322057100098262', $f['ogrn']);
        $this->assertArrayNotHasKey('kpp', $f);
        $this->assertSame('044525974', $f['bik']);
        $this->assertSame('40802810300006347460', $f['account']);
        $this->assertSame('30101810145250000974', $f['corr_account']);
        $this->assertSame('ИП Мирзаев Мурад Ибрагимгаджиевич', $f['name']);
        $this->assertSame('368540, Респ Дагестан, Карабудахкентский р-н, село Манаскент, Турали № 6', $f['legal_address']);
    }

    public function test_quotes(): void
    {
        $this->assertSame('ООО «ТО «ПЕРСПЕКТИВА»»', CardText::quotes('ООО "ТО "ПЕРСПЕКТИВА"'));
        $this->assertSame('ПАО «Сбербанк»', CardText::quotes('ПАО «Сбербанк»'));
    }
}
