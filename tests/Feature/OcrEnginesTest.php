<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\Ocr\NoOcr;
use Lzhx00\RagCore\Ocr\OcrEngine;
use Lzhx00\RagCore\Ocr\OcrException;
use Lzhx00\RagCore\Ocr\OcrFactory;
use Lzhx00\RagCore\Ocr\OcrResult;
use Lzhx00\RagCore\Ocr\TesseractOcr;
use Lzhx00\RagCore\Ocr\VisionOcr;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Lzhx00\RagCore\Tests\TestCase;

class OcrEnginesTest extends TestCase
{
    private const DIR = 'storage/framework/testing/rag-ocr';

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(base_path(self::DIR));
        File::ensureDirectoryExists(base_path(self::DIR));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path(self::DIR));

        parent::tearDown();
    }

    // ── Choosing the engine ───────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_the_engine_is_chosen_by_the_ocr_driver_setting(?string $driver, string $class): void
    {
        config(['rag.ocr_driver' => $driver]);

        $this->assertInstanceOf($class, $this->app->make(OcrEngine::class));
    }

    public static function drivers(): array
    {
        return [
            'not set'      => [null, NoOcr::class],
            'none'         => ['none', NoOcr::class],
            'vision'       => ['vision', VisionOcr::class],
            'tesseract'    => ['tesseract', TesseractOcr::class],
            'upper case'   => ['Tesseract', TesseractOcr::class],
            'a class name' => [FixedTextOcr::class, FixedTextOcr::class],
        ];
    }

    public function test_an_unknown_driver_is_rejected_by_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/OCR_DRIVER 'paddle' is not supported/");

        OcrFactory::make('paddle');
    }

    public function test_with_ocr_off_the_engine_says_how_to_turn_it_on(): void
    {
        $this->expectException(OcrException::class);
        $this->expectExceptionMessageMatches('/OCR_DRIVER/');

        (new NoOcr())->recognize('/tmp/page.png');
    }

    // ── Tesseract ─────────────────────────────────────────────────────────────

    public function test_tesseract_output_loses_the_spaces_and_half_width_punctuation_it_adds_to_chinese(): void
    {
        $raw = <<<'TXT'
        第 二 章 出 差 與 費用 報銷

        國 內 出 差 : 住宿 費 上 限 為 每 晚 新 台 幣 3,200 元 , 膳 雜 費 每 日 600
        元 , 交通 費 檢 據 實報實銷 。 高 鐵 限 搭 標準 車 廂 。
        須 填 寫 費 用 報銷 單 FN-1108
        並 附 上 所 有 單據 正本 , 是 否 逾期 ?
        Contact: support@example.com, ext. 1234
        TXT;

        $this->assertSame(
            <<<'TXT'
            第二章出差與費用報銷

            國內出差：住宿費上限為每晚新台幣 3,200 元，膳雜費每日 600
            元，交通費檢據實報實銷。高鐵限搭標準車廂。
            須填寫費用報銷單 FN-1108
            並附上所有單據正本，是否逾期？
            Contact: support@example.com, ext. 1234
            TXT,
            TesseractOcr::tidy($raw),
        );
    }

    public function test_tesseract_is_run_with_the_configured_program_languages_and_data_folder(): void
    {
        config(['rag.tesseract_bin' => '/opt/bin/tesseract', 'rag.tesseract_lang' => 'chi_tra+eng', 'rag.tesseract_data_dir' => '/data/tess']);
        Process::fake(['*' => Process::result("請 假 規定\n")]);

        $result = (new TesseractOcr())->recognize('/scans/page.png');

        $this->assertSame('請假規定', $result->text);
        $this->assertFalse($result->truncated);
        $this->assertSame([], $result->notes);
        Process::assertRan(fn($process) => $process->command === [
            '/opt/bin/tesseract', '/scans/page.png', 'stdout', '-l', 'chi_tra+eng', '--psm', '1', '--tessdata-dir', '/data/tess',
        ]);
    }

    public function test_tesseract_is_asked_to_work_out_which_way_up_the_page_is(): void
    {
        Process::fake(['*' => Process::result("請 假 規定\n")]);

        (new TesseractOcr())->recognize('/scans/sideways.png');

        // --psm 3 reads the page as it lies; a sideways scan then comes out as meaningless letters.
        Process::assertRan(fn($process) => array_slice($process->command, -2) === ['--psm', '1']);
    }

    public function test_a_page_is_still_read_when_the_data_for_turning_it_is_not_installed_and_that_is_said(): void
    {
        // What Tesseract really prints without osd.traineddata: exit code 0, the page read as it lies.
        Process::fake(['*' => Process::result(
            "請 假 規定\n",
            "Error opening data file /usr/share/tessdata/osd.traineddata\nFailed loading language 'osd'\nTesseract couldn't load any languages!\n"
                . "Warning: Auto orientation and script detection requested, but osd language failed to load\n",
            0,
        )]);

        $result = (new TesseractOcr())->recognize('/scans/page.png');

        $this->assertSame('請假規定', $result->text);
        $this->assertSame([TesseractOcr::NO_OSD], $result->notes);
        $this->assertStringContainsString('osd.traineddata', TesseractOcr::NO_OSD);
        $this->assertStringContainsString('TESSERACT_DATA_DIR', TesseractOcr::NO_OSD);
    }

    public function test_a_tesseract_failure_carries_the_programs_own_message(): void
    {
        Process::fake(['*' => Process::result('', 'Error opening data file /usr/share/tessdata/chi_tra.traineddata', 1)]);

        $this->expectException(OcrException::class);
        $this->expectExceptionMessageMatches('/chi_tra\.traineddata/');

        (new TesseractOcr())->recognize('/scans/page.png');
    }

    public function test_text_read_without_one_of_the_languages_is_not_accepted(): void
    {
        // What Tesseract really does when chi_tra is not installed and "chi_tra+eng" is asked for: exit code 0.
        Process::fake(['*' => Process::result(
            "BIB HARARE\n\nMALS : FEMEMAGRA AM 3,200\n",
            "Error opening data file /usr/share/tessdata/chi_tra.traineddata\nFailed loading language 'chi_tra'\nEstimating resolution as 185\n",
            0,
        )]);

        $this->expectException(OcrException::class);
        $this->expectExceptionMessageMatches('/no language data for chi_tra\. .*TESSERACT_DATA_DIR/');

        (new TesseractOcr())->recognize('/scans/page.png');
    }

    public function test_missing_helper_data_that_was_not_asked_for_does_not_reject_the_text(): void
    {
        // chi_tra looks for chi_tra_vert (vertical text) and carries on without it.
        Process::fake(['*' => Process::result("請 假 規定\n", "Failed loading language 'chi_tra_vert'\nEstimating resolution as 185\n", 0)]);

        $this->assertSame('請假規定', (new TesseractOcr())->recognize('/scans/page.png')->text);
    }

    // ── Vision model ──────────────────────────────────────────────────────────

    public function test_the_vision_engine_sends_the_image_to_the_configured_model(): void
    {
        config(['rag.ocr_base_url' => 'http://ocr.test/v1', 'rag.ocr_api_key' => 'secret', 'rag.ocr_model' => 'glm-ocr', 'rag.ocr_prompt' => 'Text Recognition:']);
        Http::fake(['ocr.test/*' => Http::response(['choices' => [['message' => ['content' => "請假規定\n第一條"], 'finish_reason' => 'stop']]])]);

        $png    = $this->image('small.png', 400, 300);
        $engine = new VisionOcr();
        $result = $engine->recognize($png);

        $this->assertSame("請假規定\n第一條", $result->text);
        $this->assertFalse($result->truncated);
        $this->assertSame('vision:glm-ocr', $engine->name());

        Http::assertSent(function (Request $request) use ($png) {
            $content = $request['messages'][0]['content'];

            return $request->url() === 'http://ocr.test/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer secret')
                && $request['model'] === 'glm-ocr'
                && $content[0] === ['type' => 'text', 'text' => 'Text Recognition:']
                // An image that is already small enough is sent exactly as it is on disk.
                && $content[1]['image_url']['url'] === 'data:image/png;base64,' . base64_encode(file_get_contents($png));
        });
    }

    #[DataProvider('largeImages')]
    public function test_a_large_image_is_scaled_down_before_it_is_sent(int $width, int $height, int $sentWidth, int $sentHeight): void
    {
        config(['rag.ocr_base_url' => 'http://ocr.test/v1', 'rag.ocr_image_width' => 1000]);
        Http::fake(['ocr.test/*' => Http::response(['choices' => [['message' => ['content' => 'text'], 'finish_reason' => 'stop']]])]);

        (new VisionOcr())->recognize($this->image('scan.jpg', $width, $height));

        Http::assertSent(function (Request $request) use ($sentWidth, $sentHeight) {
            $url = $request['messages'][0]['content'][1]['image_url']['url'];
            $this->assertStringStartsWith('data:image/png;base64,', $url);
            $size = getimagesizefromstring(base64_decode(substr($url, strlen('data:image/png;base64,'))));

            return [$size[0], $size[1]] === [$sentWidth, $sentHeight];
        });
    }

    public static function largeImages(): array
    {
        return [
            'an A4 scan at 200 dpi'  => [1654, 2339, 1000, 1414],
            'a wide slide'           => [2000, 1125, 1000, 563],
            'a very tall screenshot' => [1000, 4000, 375, 1500],
        ];
    }

    public function test_an_answer_cut_off_by_the_token_limit_is_marked_as_truncated(): void
    {
        config(['rag.ocr_base_url' => 'http://ocr.test/v1']);
        Http::fake(['ocr.test/*' => Http::response(['choices' => [['message' => ['content' => '只有前半頁'], 'finish_reason' => 'length']]])]);

        $result = (new VisionOcr())->recognize($this->image('page.png', 200, 200));

        $this->assertTrue($result->truncated);
        $this->assertSame('只有前半頁', $result->text);
    }

    public function test_a_code_fence_around_the_whole_answer_is_removed(): void
    {
        config(['rag.ocr_base_url' => 'http://ocr.test/v1']);
        Http::fake(['ocr.test/*' => Http::response(['choices' => [['message' => ['content' => "```markdown\n# 請假規定\n第一條\n```"], 'finish_reason' => 'stop']]])]);

        $this->assertSame("# 請假規定\n第一條", (new VisionOcr())->recognize($this->image('page.png', 200, 200))->text);
    }

    public function test_a_failed_request_to_the_vision_model_is_an_ocr_error(): void
    {
        config(['rag.ocr_base_url' => 'http://ocr.test/v1']);
        Http::fake(['ocr.test/*' => Http::response('model "glm-ocr" not found', 404)]);

        $this->expectException(OcrException::class);
        $this->expectExceptionMessageMatches('/HTTP 404.*not found/');

        (new VisionOcr())->recognize($this->image('page.png', 200, 200));
    }

    public function test_a_file_that_is_not_an_image_the_vision_engine_can_open_is_reported(): void
    {
        $path = base_path(self::DIR . '/scan.tif');
        File::put($path, 'II*' . str_repeat("\0", 20));

        $this->expectException(OcrException::class);
        $this->expectExceptionMessageMatches('/scan\.tif.*cannot open/');

        (new VisionOcr())->recognize($path);
    }

    private function image(string $name, int $width, int $height): string
    {
        $path  = base_path(self::DIR . '/' . $name);
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        str_ends_with($name, '.png') ? imagepng($image, $path) : imagejpeg($image, $path, 80);

        return $path;
    }
}

class FixedTextOcr implements OcrEngine
{
    public function name(): string
    {
        return 'fixed';
    }

    public function recognize(string $imagePath): OcrResult
    {
        return new OcrResult('fixed text');
    }
}
