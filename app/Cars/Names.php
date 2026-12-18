<?php

namespace App\Cars;

use App\Mail\Extraction\Code;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Машина по имени из свободного текста: страховые пишут «Белджи», «хэнде крета», «митсу аутлендер», «фольц поло»,
 * «Мини COUNTRYMAN», «Changan CS35 Plus». Справочник знает латинское имя и русское (`name_ru`), словарь ниже —
 * разговорные и сокращённые написания. `find()` ищет в строке первую марку и следующие за ней слова как модель
 * (до госномера, VIN, года, скобки или тире) и возвращает канонические имена из справочника.
 */
final class Names
{
    /** Разговорное написание → slug марки. Многословные ключи сравниваются первыми. */
    private const BRANDS = [
        'хэнде' => 'hyundai', 'хендэ' => 'hyundai', 'хендай' => 'hyundai', 'хундай' => 'hyundai', 'хюндай' => 'hyundai', 'хёндэ' => 'hyundai',
        'мерс' => 'mercedes', 'мерседес' => 'mercedes', 'мерседес-бенц' => 'mercedes', 'мерседес бенц' => 'mercedes', 'mercedes' => 'mercedes', 'mercedes benz' => 'mercedes',
        'фольц' => 'volkswagen', 'фольксваген' => 'volkswagen', 'фольцваген' => 'volkswagen', 'фольксфаген' => 'volkswagen', 'вв' => 'volkswagen', 'vw' => 'volkswagen',
        'митсу' => 'mitsubishi', 'мицубиси' => 'mitsubishi', 'митсубиси' => 'mitsubishi', 'мицубиши' => 'mitsubishi',
        'бмв' => 'bmw', 'чери' => 'chery', 'черри' => 'chery', 'эксид' => 'exeed', 'экзид' => 'exeed',
        'лисян' => 'lixiang', 'лисянг' => 'lixiang', 'ли ауто' => 'lixiang', 'li auto' => 'lixiang', 'li' => 'lixiang',
        'тенет' => 'tenet', 'хавал' => 'haval', 'хавейл' => 'haval', 'хавейль' => 'haval', 'чанган' => 'changan', 'белджи' => 'belgee', 'белжи' => 'belgee',
        'вольво' => 'volvo', 'рено' => 'renault', 'опель' => 'opel', 'ауди' => 'audi', 'мини' => 'mini',
        'лада' => 'lada', 'ваз' => 'lada', 'танк' => 'tank', 'газ' => 'gaz', 'газель' => 'gaz', 'соболь' => 'gaz',
        'шкода' => 'skoda', 'киа' => 'kia', 'ниссан' => 'nissan', 'форд' => 'ford', 'тойота' => 'toyota', 'тоёта' => 'toyota', 'лексус' => 'lexus',
        'хонда' => 'honda', 'мазда' => 'mazda', 'субару' => 'subaru', 'сузуки' => 'suzuki', 'джили' => 'geely', 'джилли' => 'geely', 'омода' => 'omoda',
        'джаку' => 'jaecoo', 'джейку' => 'jaecoo', 'джеку' => 'jaecoo', 'москвич' => 'moskvich', 'порш' => 'porsche', 'порше' => 'porsche',
        'рендж ровер' => 'land-rover', 'ренж ровер' => 'land-rover', 'ленд ровер' => 'land-rover', 'лэнд ровер' => 'land-rover', 'range rover' => 'land-rover',
        'инфинити' => 'infiniti', 'линк' => 'lynk-co', 'линк энд ко' => 'lynk-co', 'lynk' => 'lynk-co', 'lynk&co' => 'lynk-co',
        'камаз' => 'kamaz', 'уаз' => 'uaz', 'вояж' => 'voyah', 'аито' => 'aito', 'зикр' => 'zeekr', 'зикер' => 'zeekr', 'джетур' => 'jetour', 'джетта' => 'jetta',
        'хонгци' => 'hongqi', 'хунци' => 'hongqi', 'тонар' => 'tonar', 'пежо' => 'peugeot', 'ситроен' => 'citroen', 'фиат' => 'fiat', 'шевроле' => 'chevrolet', 'шевролет' => 'chevrolet',
        'дэу' => 'daewoo', 'дэо' => 'daewoo', 'ссангйонг' => 'ssangyong', 'санг йонг' => 'ssangyong', 'джип' => 'jeep', 'додж' => 'dodge', 'кадиллак' => 'cadillac', 'крайслер' => 'chrysler',
        'сеат' => 'seat', 'вольцваген' => 'volkswagen', 'акура' => 'acura', 'датсун' => 'datsun', 'равон' => 'ravon', 'хайма' => 'haima', 'фав' => 'faw', 'дунфэн' => 'dongfeng', 'донгфенг' => 'dongfeng',
        'байк' => 'baic', 'джак' => 'jac', 'сяоми' => 'xiaomi', 'бид' => 'byd', 'бюик' => 'buick', 'ягуар' => 'jaguar', 'альфа ромео' => 'alfa-romeo', 'смарт' => 'smart',
        // Сокращения из имён файлов актов («Альфа акт 1 воях фри 2290», «мб гле», «суб фор») и частые опечатки.
        'воях' => 'voyah', 'вояхс' => 'voyah', 'джаэко' => 'jaecoo', 'джаэка' => 'jaecoo', 'джаеко' => 'jaecoo', 'мб' => 'mercedes', 'м-б' => 'mercedes', 'm-b' => 'mercedes', 'мерсседес бенц' => 'mercedes', 'mersedes-benz' => 'mercedes', 'mersedes' => 'mercedes',
        'кроне' => 'krone', 'ситрак' => 'sitrak', 'кайи' => 'kaiyi', 'кайя' => 'kaiyi', 'суб' => 'subaru', 'lambo' => 'lamborghini', 'ламбо' => 'lamborghini', 'донфенг' => 'dongfeng', 'буд' => 'byd', 'бид' => 'byd',
        // Автобус Higer, Dongfeng Fengon, полуприцепы FoxTank — Совкомбанк 12.10.2026, в справочнике их не было.
        'higer' => 'higer', 'хайгер' => 'higer', 'хигер' => 'higer', 'fengon' => 'fengon', 'фенгон' => 'fengon', 'foxtank' => 'foxtank', 'фокстанк' => 'foxtank',
        'даф' => 'daf', 'daf' => 'daf', 'ман' => 'man', 'man' => 'man', 'krone' => 'krone', 'sitrak' => 'sitrak', 'belava' => 'belava', 'rr' => 'land-rover', 'шеви' => 'chevrolet', 'кадилак' => 'cadillac', 'хэндэ' => 'hyundai', 'хенде' => 'hyundai', 'хундэ' => 'hyundai', 'митсубиши' => 'mitsubishi', 'mitsi' => 'mitsubishi',
        'фольксавен' => 'volkswagen', 'фольксвагн' => 'volkswagen', 'beelgee' => 'belgee', 'белгее' => 'belgee', 'фхавал' => 'haval', 'нисан' => 'nissan', 'nisan' => 'nissan', 'лендровер' => 'land-rover', 'ленд-ровер' => 'land-rover',
        'scoda' => 'skoda', 'шкода' => 'skoda', 'infinity' => 'infiniti', 'кия' => 'kia', 'kia' => 'kia', 'kio' => 'kia',
        // Написания из имён файлов актов Альфы и тем писем, которых словарь не знал.
        'ликсианг' => 'lixiang', 'ликсиан' => 'lixiang', 'лихсианг' => 'lixiang', 'лехус' => 'lexus', 'лексуз' => 'lexus',
        'хуиндай' => 'hyundai', 'хундай' => 'hyundai', 'субар' => 'subaru', 'субару' => 'subaru', 'аккура' => 'acura',
        'лэен ровер' => 'land-rover', 'ленд ровер' => 'land-rover', 'соллерс' => 'sollers', 'солерс' => 'sollers', 'forland' => 'forland', 'форланд' => 'forland',
        'эволют' => 'evolute', 'эвалют' => 'evolute',
        // Опечатки из таблицы стоянки: «Mercedes-Benc GLE», «Mercedes-AMG», «Сhevrolet» с русской С, «Луидор».
        'mercedes-benc' => 'mercedes', 'mercedes-bens' => 'mercedes', 'mercedes-amg' => 'mercedes', 'сhevrolet' => 'chevrolet', 'луидор' => 'luidor', 'luidor' => 'luidor', 'черит' => 'chery', 'чанганг' => 'changan', 'джетур' => 'jetour', 'белава' => 'belava', 'ченлонг' => 'chenglong', 'chenglong' => 'chenglong',
    ];

    /** Разговорное написание модели → как в справочнике. */
    private const MODELS = [
        'крета' => 'Creta', 'солярис' => 'Solaris', 'туссан' => 'Tucson', 'туксон' => 'Tucson', 'санта фе' => 'Santa Fe', 'элантра' => 'Elantra', 'соната' => 'Sonata', 'палисад' => 'Palisade',
        'тиго 7 про макс' => 'Tiggo 7 Pro Max', 'тиго 7 про' => 'Tiggo 7 Pro', 'тиго 8 про макс' => 'Tiggo 8 Pro Max', 'тиго 8 про' => 'Tiggo 8 Pro', 'тиго 4' => 'Tiggo 4', 'тиго 7' => 'Tiggo 7', 'тиго 8' => 'Tiggo 8', 'тиго' => 'Tiggo',
        'джолион' => 'Jolion', 'джулион' => 'Jolion', 'ф7' => 'F7', 'ф7х' => 'F7x', 'х9' => 'H9', 'х6' => 'H6', 'даргo' => 'Dargo', 'дарго' => 'Dargo',
        'алсвин' => 'Alsvin', 'уни-к' => 'UNI-K', 'уни-т' => 'UNI-T', 'уни-в' => 'UNI-V',
        'икстреил' => 'X-Trail', 'икстрейл' => 'X-Trail', 'х-трайл' => 'X-Trail', 'х-трейл' => 'X-Trail', 'x trail' => 'X-Trail', 'кашкай' => 'Qashqai', 'альмера' => 'Almera', 'террано' => 'Terrano', 'мурано' => 'Murano',
        'аутлендер' => 'Outlander', 'лансер' => 'Lancer', 'паджеро' => 'Pajero', 'асх' => 'ASX',
        'поло' => 'Polo', 'тигуан' => 'Tiguan', 'пассат' => 'Passat', 'туарег' => 'Touareg', 'джетта' => 'Jetta', 'гольф' => 'Golf',
        'октавия' => 'Octavia', 'рапид' => 'Rapid', 'кодиак' => 'Kodiaq', 'карок' => 'Karoq', 'суперб' => 'Superb',
        'гранта' => 'Granta', 'веста' => 'Vesta', 'ларгус' => 'Largus', 'нива' => 'Niva', 'калина' => 'Kalina', 'приора' => 'Priora', 'хрей' => 'XRAY',
        'куга' => 'Kuga', 'фокус' => 'Focus', 'мондео' => 'Mondeo', 'эксплорер' => 'Explorer', 'транзит' => 'Transit',
        'астра' => 'Astra', 'корса' => 'Corsa', 'инсигния' => 'Insignia', 'мокка' => 'Mokka',
        'соренто' => 'Sorento', 'спортейдж' => 'Sportage', 'рио' => 'Rio', 'сид' => 'Ceed', 'оптима' => 'Optima', 'церато' => 'Cerato', 'селтос' => 'Seltos', 'к5' => 'K5',
        'макан' => 'Macan', 'кайен' => 'Cayenne', 'кайенн' => 'Cayenne', 'панамера' => 'Panamera',
        'л9' => 'L9', 'л7' => 'L7', 'л6' => 'L6', 'тхл' => 'TXL', 'лх' => 'LX', 'вх' => 'VX', 'рх' => 'RX', 'т8' => 'T8', 'т7' => 'T7',
        'х1' => 'X1', 'х3' => 'X3', 'х4' => 'X4', 'х5' => 'X5', 'х7' => 'X7',
        'аркана' => 'Arkana', 'дастер' => 'Duster', 'логан' => 'Logan', 'сандеро' => 'Sandero', 'каптур' => 'Kaptur',
        'каунтримен' => 'Countryman', 'кантримен' => 'Countryman', 'купер' => 'Cooper',
        '7er' => '7 серии', '5er' => '5 серии', '3er' => '3 серии', 'а7' => 'A7', 'а6' => 'A6', 'а4' => 'A4', 'q7' => 'Q7', 'q5' => 'Q5', 'q3' => 'Q3',
        'камри' => 'Camry', 'королла' => 'Corolla', 'рав4' => 'RAV4', 'рав 4' => 'RAV4', 'ленд крузер' => 'Land Cruiser', 'прадо' => 'Land Cruiser Prado', 'хайлендер' => 'Highlander',
        'витара' => 'Vitara', 'гранд витара' => 'Grand Vitara', 'джимни' => 'Jimny', 'сх-5' => 'CX-5', 'сх5' => 'CX-5', 'сх-9' => 'CX-9', 'форестер' => 'Forester', 'аутбек' => 'Outback',
        'газель' => 'ГАЗель', 'газель некст' => 'ГАЗель NEXT', 'соболь' => 'Соболь', 'спорт' => 'Sport', 'рендж ровер спорт' => 'Range Rover Sport', 'рендж ровер' => 'Range Rover', 'дискавери' => 'Discovery', 'дефендер' => 'Defender',
        'с450' => 'C 450', 'е200' => 'E 200', 'е220' => 'E 220', 'глс' => 'GLS', 'гле' => 'GLE', 'глц' => 'GLC', 'глк' => 'GLK', 'гла' => 'GLA', 'мл' => 'ML', 'спринтер' => 'Sprinter', 'вито' => 'Vito', 'в-класс' => 'V-Class',
        'фри' => 'Free', 'дрим' => 'Dream', 'м9' => 'M9', 'м7' => 'M7', 'м5' => 'M5',
        'фор' => 'Forester', 'сд' => 'SD', 'с7н' => 'C7H', 'джи 8' => 'J8', 'джи8' => 'J8', 'джи 7' => 'J7', 'джи7' => 'J7', 'дашинг' => 'Dashing', 'танг' => 'Tang', 'траверс' => 'Traverse', 'эскалейд' => 'Escalade',
        // Модели из имён файлов актов Альфы: «хундай тускон», «ниссан терано», «чанган юни к», «джили монджаро».
        'тускон' => 'Tucson', 'терано' => 'Terrano', 'серато' => 'Cerato', 'йети' => 'Yeti', 'рдх' => 'RDX',
        'юни к' => 'UNI-K', 'юни т' => 'UNI-T', 'юни в' => 'UNI-V', 'х трейл' => 'X-Trail', 'х трайл' => 'X-Trail',
        'хантер плюс' => 'Hunter Plus', 'хантер' => 'Hunter', 'монджаро' => 'Monjaro', 'кулрей' => 'Coolray',
        'атлас' => 'Atlas', 'тугелла' => 'Tugella', 'ай про' => 'i-Pro', 'атлант' => 'Атлант',
        'сорлярис' => 'Solaris', 'соларис' => 'Solaris', 'ай30' => 'i30', 'таурег' => 'Touareg', 'велар' => 'Range Rover Velar', 'актрос' => 'Actros', 'в300д' => 'V 300 d', 'x350' => 'X 350',
    ];

    /** Модели, по которым марка ясна и без неё (имена файлов актов без марки). */
    private const MODEL_BRANDS = [
        'джулион' => 'haval', 'джолион' => 'haval', 'дарго' => 'haval', 'тигуан' => 'volkswagen', 'таурег' => 'volkswagen', 'туарег' => 'volkswagen', 'поло' => 'volkswagen', 'пассат' => 'volkswagen',
        'дашинг' => 'jetour', 'солярис' => 'hyundai', 'соларис' => 'hyundai', 'сорлярис' => 'hyundai', 'крета' => 'hyundai', 'туссан' => 'hyundai', 'элантра' => 'hyundai', 'санта фе' => 'hyundai',
        'рио' => 'kia', 'спортейдж' => 'kia', 'соренто' => 'kia', 'церато' => 'kia', 'селтос' => 'kia', 'октавия' => 'skoda', 'рапид' => 'skoda', 'кодиак' => 'skoda', 'карок' => 'skoda',
        'камри' => 'toyota', 'королла' => 'toyota', 'рав4' => 'toyota', 'рав 4' => 'toyota', 'гранта' => 'lada', 'веста' => 'lada', 'ларгус' => 'lada', 'нива' => 'lada', 'кашкай' => 'nissan', 'икстрейл' => 'nissan',
        'аутлендер' => 'mitsubishi', 'аутбек' => 'subaru', 'форестер' => 'subaru', 'алсвин' => 'changan', 'джолион' => 'haval', 'ф7' => 'haval', 'ф7х' => 'haval', 'дастер' => 'renault', 'логан' => 'renault', 'аркана' => 'renault',
        'куга' => 'ford', 'фокус' => 'ford', 'тхл' => 'exeed', 'газель' => 'gaz', 'соболь' => 'gaz', 'эскалейд' => 'cadillac', 'траверс' => 'chevrolet', 'спринтер' => 'mercedes', 'вито' => 'mercedes',
    ];

    /** Марки, которых в справочнике может не быть: как завести. */
    private const CREATE = ['sollers' => 'Sollers', 'evolute' => 'Evolute', 'krone' => 'Krone', 'sitrak' => 'Sitrak', 'daf' => 'DAF', 'man' => 'MAN', 'belava' => 'Belava', 'chenglong' => 'Chenglong', 'moskvich' => 'Москвич', 'exeed' => 'Exeed', 'tonar' => 'Тонар', 'luidor' => 'Луидор', 'lada' => 'Lada', 'belgee' => 'Belgee', 'tenet' => 'Tenet', 'lixiang' => 'Lixiang', 'aito' => 'Aito', 'voyah' => 'Voyah', 'jaecoo' => 'Jaecoo', 'tank' => 'Tank', 'lynk-co' => 'Lynk & Co', 'jetour' => 'Jetour', 'hongqi' => 'Hongqi', 'zeekr' => 'Zeekr', 'omoda' => 'Omoda', 'kamaz' => 'КАМАЗ', 'uaz' => 'УАЗ', 'gaz' => 'ГАЗ', 'forland' => 'Forland', 'higer' => 'Higer', 'fengon' => 'Fengon', 'foxtank' => 'FoxTank'];

    /** Тот же завод под другим slug в справочнике. */
    private const ALT = ['lada' => 'vaz', 'lixiang' => 'li-auto', 'lynk-co' => 'lynk-and-co', 'mercedes' => 'mercedes-benz'];

    /** Год, номер акта, госномер, VIN, скобка, тире, служебные слова — на них модель заканчивается. */
    private const STOP = '/^(?:\(|[-–—]|,|;|:|фото|гос\.?|госномер|vin|вин|г\.?в\.?|\d{4}|\d{2}\.\d{2}\.\d{2,4}|[АВЕКМНОРСТУХ]\d{3}[АВЕКМНОРСТУХ]{2}\d{2,3}|[АВЕКМНОРСТУХ]{2}\d{4}\d{2,3}|[A-HJ-NPR-Z0-9]{17}|на|в|по|для|от|и)$/iu';

    /** Заглавные кириллические буквы, которые OCR ставит вместо латинских (и «З» вместо тройки). */
    private const LATIN = ['А' => 'A', 'В' => 'B', 'С' => 'C', 'Е' => 'E', 'Н' => 'H', 'К' => 'K', 'М' => 'M', 'О' => 'O', 'Р' => 'P', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y', 'З' => '3'];

    /**
     * Первая марка в строке и модель за ней. @return array{brand: Brand, model: ?string, before: string, after: string}|null
     */
    public static function find(string $text): ?array
    {
        // Скобки с уточнениями («TENET (Е D Е) T 7», «Nissan X-Trail (Т367ВН790)») к имени не относятся.
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\([^)]*\)/u', ' ', $text)));
        if ($text === '') {
            return null;
        }
        $words = preg_split('/\s+/u', $text) ?: [];
        $n = count($words);
        for ($i = 0; $i < $n; $i++) {
            for ($len = 3; $len >= 1; $len--) {
                if ($i + $len > $n) {
                    continue;
                }
                $phrase = implode(' ', array_slice($words, $i, $len));
                $brand = self::brand($phrase);
                if (! $brand) {
                    continue;
                }
                [$model, $used] = self::modelAfter($brand, array_slice($words, $i + $len), $phrase);

                return [
                    'brand' => $brand,
                    'model' => $model,
                    'before' => self::clean(implode(' ', array_slice($words, 0, $i))),
                    'after' => self::clean(implode(' ', array_slice($words, $i + $len + $used))),
                ];
            }
        }
        // Марки нет, но модель говорит за неё: «Альфа акт 1 джулион 1234», «тигуан», «дашинг».
        for ($i = 0; $i < $n; $i++) {
            for ($len = 3; $len >= 1; $len--) {
                if ($i + $len > $n) {
                    continue;
                }
                $key = self::key(implode(' ', array_slice($words, $i, $len)));
                if (isset(self::MODEL_BRANDS[$key]) && ($brand = self::bySlug(self::MODEL_BRANDS[$key]))) {
                    return [
                        'brand' => $brand,
                        'model' => self::MODELS[$key] ?? implode(' ', array_slice($words, $i, $len)),
                        'before' => self::clean(implode(' ', array_slice($words, 0, $i))),
                        'after' => self::clean(implode(' ', array_slice($words, $i + $len))),
                    ];
                }
            }
        }

        return null;
    }

    /** Марка по любому написанию: словарь, потом справочник (латиница, русское имя, slug). */
    public static function brand(string $phrase): ?Brand
    {
        $key = self::key($phrase);
        if ($key === '' || mb_strlen($key) < 2) {
            return null;
        }
        if ($slug = self::BRANDS[$key] ?? null) {
            return self::bySlug($slug);
        }
        $index = self::index();
        $id = $index[$key] ?? null;

        return $id ? Brand::find($id) : null;
    }

    /**
     * Модель — слова после марки до стоп-слова, не больше четырёх: сначала словарь, потом справочник моделей марки
     * (самое длинное совпадение), иначе слова как есть. @return array{?string, int} модель и сколько слов ушло
     */
    private static function modelAfter(Brand $brand, array $rest, string $brandPhrase): array
    {
        $take = [];
        foreach ($rest as $w) {
            if (count($take) >= 4 || preg_match(self::STOP, $w)) {
                break;
            }
            $take[] = $w;
        }
        // «Соболь», «ГАЗель» — марка ГАЗ, модель в самом слове.
        if (! $take && isset(self::MODELS[self::key($brandPhrase)]) && (self::BRANDS[self::key($brandPhrase)] ?? null) === $brand->slug && self::key($brandPhrase) !== $brand->slug) {
            return [self::MODELS[self::key($brandPhrase)], 0];
        }
        for ($len = count($take); $len >= 1; $len--) {
            // Одиночная буква с цифрами — одно слово («T 7» → «T7»); «рендж ровер спорт» — модель вместе с маркой.
            $phrase = (string) preg_replace('/\b([A-Za-zА-Яа-я])\s+(\d)/u', '$1$2', implode(' ', array_slice($take, 0, $len)));
            foreach ([self::key($brandPhrase.' '.$phrase), self::key($phrase)] as $key) {
                if (isset(self::MODELS[$key])) {
                    return [self::MODELS[$key], $len];
                }
            }
            $known = $brand->models()->where(fn ($q) => $q->whereRaw('lower(name) = ?', [mb_strtolower($phrase)])->orWhereRaw('lower(name_ru) = ?', [mb_strtolower($phrase)])->orWhere('slug', Brand::slugFor($phrase)))->first();
            if ($known) {
                return [$known->name, $len];
            }
        }
        if (! $take) {
            return [null, 0];
        }
        // Незнакомая модель: одиночная буква с цифрами склеивается («T 7» → «T7»), латиница как написана, кириллица — с заглавной.
        $raw = (string) preg_replace('/\b([A-Za-zА-Яа-я])\s+(\d)/u', '$1$2', implode(' ', $take));
        $raw = self::clean((string) preg_replace('/\s+/u', ' ', $raw));

        return [$raw === '' ? null : (preg_match('/[А-Яа-я]/u', $raw) ? mb_convert_case($raw, MB_CASE_TITLE) : $raw), count($take)];
    }

    /**
     * Слова скана латиницей: OCR с русским словарём читает «HAVAL H3» как «НАVАL НЗ», «CHANGAN» как «СНАМСАМ».
     * Переводится только слово из заглавных букв, у которых есть латинский двойник; «ауди» и «Омода» остаются.
     */
    public static function latin(string $s): string
    {
        return (string) preg_replace_callback('/[\p{Lu}\d\-]+/u', fn ($m) => preg_match('/^[A-ZАВСЕНКМОРТХУЗ0-9\-]+$/u', $m[0]) ? strtr($m[0], self::LATIN) : $m[0], $s);
    }

    /** Марка по слову с одной-двумя опечатками OCR («CHAMCAM» → Changan): только латиница от четырёх букв и единственный ближайший. */
    public static function brandNear(string $word): ?Brand
    {
        $key = self::key($word);
        if (! preg_match('/^[a-z]{4,}$/', $key)) {
            return null;
        }
        $limit = strlen($key) >= 6 ? 2 : 1;
        $best = [];
        foreach (array_merge(array_map(fn ($slug) => [$slug, null], self::BRANDS), array_map(fn ($id) => [null, $id], self::index())) as $name => [$slug, $id]) {
            $name = (string) $name;
            if (! preg_match('/^[a-z]{4,}$/', $name) || ($d = levenshtein($key, $name)) > $limit) {
                continue;
            }
            $best[$d][$slug ?? 'id:'.$id] = [$slug, $id];
        }
        if (! $best) {
            return null;
        }
        ksort($best);
        $top = reset($best);
        if (count($top) !== 1) {
            return null;
        }
        [$slug, $id] = reset($top);

        return $slug ? self::bySlug($slug) : Brand::find($id);
    }

    /** Марка по модели, которая в справочнике есть только у одной марки: «MONJARO» → Geely, «JOLION» → Haval; «H5» — у трёх, нет. */
    public static function brandByModel(string $phrase): ?Brand
    {
        $flat = self::flat($phrase);
        if (mb_strlen($flat) < 3 || ! preg_match('/\p{L}/u', $flat)) {
            return null;
        }
        $ids = self::models()[$flat] ?? [];

        return count($ids) === 1 ? Brand::find(array_key_first($ids)) : null;
    }

    /**
     * Другие написания слова поиска, которые знает справочник (18.12.2026, владелец про поиск: «не находит»): «хендай» и
     * «хундай» — в справочнике «Хендэ», «монджаро» — «Монжаро», «naval» — Haval, «Х6» русской буквой — X6. Только у слова,
     * что не кусок ни одного имени марок и моделей наших машин: словарь разговорных имён (`BRANDS`, `MODELS`), кириллица
     * того же начертания латиницей — у слова с цифрой или латинской буквой, иначе ближайшие по звучанию (транслит,
     * расстояние в одну-две буквы). Всё в памяти процесса: на слово запроса к базе нет.
     *
     * @return array{brands: list<string>, models: list<string>} куски имён строчными — для `like` марки и модели
     */
    public static function spellings(string $word): array
    {
        $word = self::key($word);
        $spell = self::spell();
        if (isset(self::$spelled[$word])) {
            return self::$spelled[$word];
        }
        $brands = $models = [];
        // Слово и так кусок имени — `like` найдёт его сам: «газель» — модель «ГАЗель», а не вся марка ГАЗ по словарю.
        if (preg_match('/\p{L}/u', $word) && ! str_contains($spell['hay'], $word)) {
            if (($slug = self::BRANDS[$word] ?? null) && ($name = self::slugName($spell['slugs'], $slug))) {
                $brands[] = $name;
            }
            if ($model = self::MODELS[$word] ?? null) {
                $models[] = mb_strtolower($model);
            }
            // «Х6», «Нs», «сх-5»: русская буква того же начертания в латинском имени.
            if (preg_match('/\p{Cyrillic}/u', $word) && preg_match('/[a-z0-9]/', $word)) {
                $latin = mb_strtolower(strtr(mb_strtoupper($word), Code::HOMOGLYPHS));
                if (preg_match('/^[a-z0-9\-]+$/', $latin)) {
                    $brands[] = $models[] = $latin;
                }
            }
            if (! $brands && ! $models && mb_strlen($word) >= 4 && preg_match('/^\p{L}+$/u', $word)) {
                [$brands, $models] = self::nearest($word, $spell['sounds']);
            }
        }
        if (count(self::$spelled) > 1000) {
            self::$spelled = [];
        }

        return self::$spelled[$word] = ['brands' => array_values(array_unique($brands)), 'models' => array_values(array_unique($models))];
    }

    /**
     * Слово что-то говорит о машине: кусок имени марки или модели наших машин (`start` — начало слова имени: «atla», «niss»)
     * или другое написание (`spellings`). Поиск в шапке так отбирает слова для прохода в другой раскладке.
     */
    public static function carWord(string $word, bool $start = false): bool
    {
        $word = self::key($word);
        if ($word === '') {
            return false;
        }
        $hay = self::spell()['hay'];
        $named = $start ? (bool) preg_match('/(?:^|[^\p{L}\p{N}])'.preg_quote($word, '/').'/mu', $hay) : str_contains($hay, $word);

        return $named || array_merge(...array_values(self::spellings($word))) !== [];
    }

    /**
     * Ближайшие имена по звучанию: расстояние Левенштейна между транслитами — одна буква у слова от четырёх знаков, две —
     * от восьми. Несколько равных — все (их ищут через «или»); больше шести — слово ничего определённого не напоминает.
     *
     * @param  array<string, array<string, array<string, true>>>  $sounds
     * @return array{list<string>, list<string>} марки и модели
     */
    private static function nearest(string $word, array $sounds): array
    {
        $sound = self::sound2($word);
        $len = strlen($sound);
        $limit = $len >= 8 ? 2 : ($len >= 4 ? 1 : 0);
        $best = $limit + 1;
        $found = [];
        foreach ($sounds as $candidate => $kinds) {
            $candidate = (string) $candidate;
            if (abs(strlen($candidate) - $len) > $limit || ($d = levenshtein($sound, $candidate)) > $limit || $d > $best) {
                continue;
            }
            if ($d < $best) {
                [$best, $found] = [$d, []];
            }
            $found[] = $kinds;
        }
        $brands = array_keys(array_merge(...array_column($found, 'b')));
        $models = array_keys(array_merge(...array_column($found, 'm')));

        return count($brands) + count($models) > 6 ? [[], []] : [$brands, $models];
    }

    /**
     * Звучание для сравнения на глаз разных записей: кириллица — латиницей («дж» — j, «ж» — j, «х» — h), латиница — к тому
     * же виду (y — i, w — v, x — ks, c перед e/i — s, иначе k), двойные буквы — одной: «хундай» и «hyundai», «кайен» и
     * «cayenne», «монджаро» и «monjaro» выходят на одну-две буквы друг от друга.
     */
    private static function sound2(string $s): string
    {
        $s = strtr(mb_strtolower($s), ['дж' => 'j', 'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'j', 'з' => 'z',
            'и' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sh', 'ъ' => '', 'ы' => 'i', 'ь' => '', 'э' => 'e', 'ю' => 'iu', 'я' => 'ia']);
        $s = (string) preg_replace(['/[^a-z]+/', '/c(?=[eiy])/'], ['', 's'], $s);
        $s = strtr($s, ['ch' => 'ch', 'sch' => 'sh', 'ph' => 'f', 'ck' => 'k', 'kh' => 'h', 'zh' => 'j', 'c' => 'k', 'q' => 'k', 'x' => 'ks', 'w' => 'v', 'y' => 'i']);

        return (string) preg_replace('/(.)\1+/', '$1', $s);
    }

    /** Имя марки по slug словаря строчными — запись справочника под другим slug первой (`ALT`), как `bySlug`, но без заведения. */
    private static function slugName(array $slugs, string $slug): ?string
    {
        if ($name = $slugs[self::ALT[$slug] ?? ''] ?? $slugs[$slug] ?? null) {
            return $name;
        }
        foreach ($slugs as $key => $name) {
            if (str_starts_with((string) $key, $slug.'-')) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Имена для поиска — в памяти процесса минуту: все марки и модели, на которых есть машины (по моделям без машин искать
     * незачем, а их в справочнике впятеро больше). `hay` — имена строчными через перевод строки (слово — кусок имени?),
     * `sounds` — звучание имени и каждого его слова от трёх букв → куски для `like` марки (`b`) и модели (`m`), и так же
     * ключи словаря разговорных имён (в `hay` их нет: `like` по ним ничего не найдёт).
     *
     * @return array{hay: string, slugs: array<string, string>, sounds: array<string, array<string, array<string, true>>>}
     */
    private static function spell(): array
    {
        if (self::$spell !== null && time() - self::$spellAt < 60) {
            return self::$spell;
        }
        self::$spellAt = time();
        self::$spelled = [];
        $hay = [];
        $sounds = [];
        $add = function (string $kind, ?string $name, ?string $pattern = null, bool $real = true) use (&$hay, &$sounds) {
            $name = mb_strtolower(trim((string) $name));
            if ($name === '') {
                return;
            }
            if ($real) {
                $hay[] = $name;
            }
            $pattern ??= $name;
            $tokens = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($tokens as $token) {
                if (mb_strlen($token) >= 3 && preg_match('/^\p{L}+$/u', $token)) {
                    $sounds[self::sound2($token)][$kind][$pattern === $name ? $token : $pattern] = true;
                }
            }
            if (count($tokens) > 1 && preg_match('/^[\p{L}\s\-]+$/u', $name)) {
                $sounds[self::sound2($name)][$kind][$pattern] = true;
            }
        };
        $slugs = [];
        foreach (DB::table('brands')->get(['slug', 'name', 'name_ru']) as $b) {
            $slugs[$b->slug] = mb_strtolower($b->name);
            $add('b', $b->name);
            $add('b', $b->name_ru, mb_strtolower($b->name));
        }
        foreach (DB::table('car_models')->whereIn('id', DB::table('cars')->whereNotNull('model_id')->select('model_id'))->distinct()->get(['name', 'name_ru']) as $m) {
            $add('m', $m->name);
            $add('m', $m->name_ru, mb_strtolower($m->name));
        }
        foreach (self::BRANDS as $key => $slug) {
            if (! str_contains($key, ' ') && ($name = self::slugName($slugs, $slug))) {
                $add('b', $key, $name, real: false);
            }
        }
        foreach (self::MODELS as $key => $model) {
            if (! str_contains($key, ' ')) {
                $add('m', $key, mb_strtolower($model), real: false);
            }
        }

        return self::$spell = ['hay' => implode("\n", $hay), 'slugs' => $slugs, 'sounds' => $sounds];
    }

    /** Модель марки, известная словарю или справочнику: пробелы не важны («CS35PLUS» → CS35 Plus), у длинных имён — опечатка OCR. */
    /** `$typos` false — без допуска опечаток OCR: человек вписал название сам («Tayron X» — не «Tayron», 11.12.2026). */
    public static function knownModel(Brand $brand, string $phrase, ?int $except = null, bool $typos = true): ?string
    {
        $phrase = self::clean((string) preg_replace('/\s+/u', ' ', $phrase));
        if ($phrase === '') {
            return null;
        }
        foreach ([self::key($brand->name.' '.$phrase), self::key($phrase)] as $key) {
            if (isset(self::MODELS[$key])) {
                return self::MODELS[$key];
            }
        }
        $flat = self::flat($phrase);
        $models = $brand->models()->when($except, fn ($q) => $q->where('id', '!=', $except))->get(['name', 'name_ru']);
        foreach ($models as $model) {
            if ($flat === self::flat($model->name) || ($model->name_ru && $flat === self::flat($model->name_ru))) {
                return $model->name;
            }
        }
        // Латинская модель русскими буквами по звучанию, как её вписывают люди: «Глц250» → GLC250, «Ср-В» → CR-V.
        if (preg_match('/\p{Cyrillic}/u', $phrase)) {
            $sound = self::flat(self::sound($phrase));
            foreach ($models as $model) {
                if ($sound === self::flat($model->name)) {
                    return $model->name;
                }
            }
            // Модель и версия двигателя слитно: «Глц250» → GLC (250 — версия, отдельной модели нет).
            $base = $models->filter(fn ($m) => preg_match('/^[a-z]{2,}$/', self::flat($m->name)) && preg_match('/^'.preg_quote(self::flat($m->name), '/').'\d{2,3}[a-z]?$/', $sound))->pluck('name')->unique();
            if ($base->count() === 1) {
                return $base->first();
            }
            // Опечатка в русском слове словаря: «Акркана» → «аркана» → Arkana, если такая модель у марки есть.
            $typo = collect(self::MODELS)->filter(fn ($name, $key) => mb_strlen($key) >= 5 && self::sameDigits($key, $phrase)
                && levenshtein(self::flat(self::sound($key)), $sound) <= 1
                && $models->contains(fn ($m) => self::flat($m->name) === self::flat($name)))->unique();
            if ($typo->count() === 1) {
                return $typo->first();
            }
        }
        // Опечатка OCR в латинице — только при тех же цифрах: Tiggo 7 и Tiggo 8 — разные модели, не опечатка.
        // Код модели — цифры с буквой-двумя (2834NE и 2834NJ — разные кузова «АвтоМаша», 18.11.2026): буквы и есть различие.
        $limit = ! $typos || preg_match_all('/\p{L}/u', $flat) < 3 ? 0 : (mb_strlen($flat) >= 7 ? 2 : (mb_strlen($flat) >= 4 ? 1 : 0));
        $near = $models->filter(fn ($m) => $limit && self::sameDigits($flat, $m->name) && levenshtein($flat, self::flat($m->name)) <= $limit)->pluck('name')->unique();

        return $near->count() === 1 ? $near->first() : null;
    }

    /** Русские буквы — латиницей по звучанию (с → c: модели пишут «С63», «СХ-5»). */
    private static function sound(string $s): string
    {
        return strtr(mb_strtolower($s), ['а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 'c', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'x', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ы' => 'y', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya', 'ъ' => '', 'ь' => '']);
    }

    private static function sameDigits(string $a, string $b): bool
    {
        return preg_replace('/\D/', '', $a) === preg_replace('/\D/', '', $b);
    }

    private static function flat(string $s): string
    {
        return (string) preg_replace('/[\s\-]+/u', '', mb_strtolower($s));
    }

    private static function key(string $s): string
    {
        return self::clean((string) preg_replace('/\s+/u', ' ', str_replace(['ё', 'Ё', '"', '«', '»'], ['е', 'Е', '', '', ''], mb_strtolower($s))));
    }

    /** Обрезать пробелы и знаки по краям — `trim` с многобайтными тире режет UTF-8. */
    public static function clean(string $s): string
    {
        return (string) preg_replace('/^[\s.,;:\-–—"«»]+|[\s.,;:\-–—"«»]+$/u', '', $s);
    }

    /** Дубль марки → запись справочника под другим slug: «lada» → vaz. @return array<string, string> */
    public static function aliases(): array
    {
        return self::ALT;
    }

    private static function bySlug(string $slug): ?Brand
    {
        // Запись справочника под другим slug — первой: «lada» — это vaz «Lada (ВАЗ)», даже если дубль «Lada» завели.
        $brand = (isset(self::ALT[$slug]) ? Brand::where('slug', self::ALT[$slug])->first() : null)
            ?? Brand::where('slug', $slug)->first()
            ?? Brand::where('slug', 'like', $slug.'-%')->first();
        if (! $brand && isset(self::CREATE[$slug])) {
            $brand = Brand::create(['slug' => $slug, 'name' => self::CREATE[$slug]]);
        }

        return $brand;
    }

    /**
     * Указатель в памяти процесса: марку ищут десятки раз на письмо, а справочник меняется редко. Живёт минуту —
     * марку, заведённую другим процессом (воркер Octane, очередь), увидят все; в своём процессе — сразу (`forget`).
     */
    private static ?array $index = null;

    private static int $indexAt = 0;

    /** @var array<string, array<int, true>>|null модель без пробелов и дефисов, строчными → её марки (`brandByModel`) */
    private static ?array $models = null;

    private static int $modelsAt = 0;

    /** @var array{hay: string, slugs: array<string, string>, sounds: array<string, array<string, array<string, true>>>}|null имена для поиска (`spell`) */
    private static ?array $spell = null;

    private static int $spellAt = 0;

    /** @var array<string, array{brands: list<string>, models: list<string>}> написания слов поиска, уже найденные (`spellings`) */
    private static array $spelled = [];

    /** Справочник марок или моделей поменялся — указатели собрать заново (`Brand::booted`, `CarModel::booted`). */
    public static function forget(): void
    {
        self::$index = null;
        self::$models = null;
        self::$spell = null;
        self::$spelled = [];
    }

    /**
     * Модели справочника по имени без пробелов и дефисов — в памяти процесса минуту. Раньше это был запрос на каждое
     * слово-кандидат, и без индекса он перебирал весь справочник моделей: ~10 мс на HDD прода, десятки раз на письмо.
     *
     * @return array<string, array<int, true>>
     */
    private static function models(): array
    {
        if (self::$models !== null && time() - self::$modelsAt < 60) {
            return self::$models;
        }
        self::$modelsAt = time();
        $flat = fn (?string $name) => mb_strtolower(str_replace([' ', '-'], '', (string) $name));
        $models = [];
        foreach (CarModel::query()->get(['brand_id', 'name', 'name_ru']) as $m) {
            foreach (array_filter([$flat($m->name), $flat($m->name_ru)]) as $key) {
                $models[$key][$m->brand_id] = true;
            }
        }

        return self::$models = $models;
    }

    /**
     * Все написания марок справочника → id: в памяти процесса, между процессами — в кэше на час по числу марок.
     * Раньше кэш спрашивали на каждый поиск, и разбор письма делал полсотни пар запросов «кэш + число марок».
     */
    private static function index(): array
    {
        if (self::$index !== null && time() - self::$indexAt < 60) {
            return self::$index;
        }
        self::$indexAt = time();

        return self::$index = Cache::remember('cars.names.index:'.Brand::count(), 3600, function () {
            $index = [];
            foreach (Brand::query()->get(['id', 'slug', 'name', 'name_ru']) as $b) {
                foreach (array_filter([$b->name, $b->name_ru, $b->slug]) as $name) {
                    $index[self::key($name)] = $b->id;
                    // «Lada (ВАЗ)», «Mercedes-Benz» → и без скобок, и через пробел.
                    $index[self::key((string) preg_replace('/\s*\(.*\)/u', '', $name))] ??= $b->id;
                    $index[self::key(str_replace('-', ' ', $name))] ??= $b->id;
                }
            }
            // Однобуквенные и общие слова из справочника («AC», «Adam», «Ram») в тексте письма — не марка.
            foreach (['ac', 'adam', 'ram', 'smart', 'seat', 'saab', 'li', 'x', 'мини'] as $noise) {
                unset($index[$noise]);
            }

            return $index;
        });
    }
}
