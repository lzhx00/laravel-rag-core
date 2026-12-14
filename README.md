# Laravel RAG Core

**專為繁體中文文件設計的 RAG 核心套件。** 
提示詞、固定回覆、標點判斷都以繁體中文為準，答案一律以繁體中文輸出。

僅提供給 PHP 程式呼叫的類別和 Artisan 指令，沒有畫面、沒有路由、沒有使用者和權限。這些由引用它的專案自己決定。

## 功能

- 把 PDF、Word、Excel、純文字檔切成段落、轉成向量，存進 Qdrant。開啟 OCR 之後，圖檔和掃描檔也能處理。
- 根據這些文件回答問題，並告訴你答案是從哪份文件、哪個章節來的。
- 找資料時向量和關鍵字並用，檔名也算在內。問題裡有料號、表單編號這類代碼時，含有該代碼的段落會排在最前面。
- 讀不到任何文字的檔案（沒有字的圖片、空白的掃描檔）會存一筆只有檔名的紀錄，還是可以用檔名找到。
- 每次問答都會留記錄，可以回報答案對或錯。確認過的答案，之後遇到類似的問題會優先參考。
- 可以用自己準備的題庫，檢查系統答得對不對、有沒有找到該找的資料。

## 目錄

- [架構](#架構)
- [需求](#需求)
- [使用](#使用)
- [指令](#指令)
- [所有設定](#所有設定)
- [用題庫檢查答案品質](#用題庫檢查答案品質)
- [OCR](#ocr)

## 架構

### 入庫流程

1. 讀出文字。PDF 用 `pdftohtml` 讀版面（見下方說明）；Word 會保留標題層級和表格；Excel 每一列算一筆；圖檔和掃描檔走 OCR。外觀和一般漢字一樣、編碼卻不同的字（PDF 字型常把「示」存成康熙部首「⽰」）會轉回一般漢字，不然搜尋對不上。
2. 照標題和段落切開，每段大約 400 字。標題是看 Markdown 標題、Word 的標題樣式、PDF 的字級和粗體，以及中文文件常見的編號（第一章、第二節、一、（一）、1.1）來判斷的。文件裡如果都沒有這些，就在段落或句子結尾依長度切。
3. 記下每一段在文件裡的順序，以及它屬於哪個章節。
4. 有章節的文件會多存一段「目錄」，內容是各章節的名稱。
5. 轉成向量，寫進 Qdrant。轉向量時，每一段前面會加上檔名（去掉副檔名，`-`、`_` 換成空格）和所在的章節，所以問「客廳的產品情境圖」也找得到「產品情境圖-客廳.jpg」。存起來的內文不變。
6. 讀不到任何文字的檔案，改存一筆「檔案紀錄」：內容只有檔名，`chunk_type` 是 `file`，入庫照樣成功，但會附上警告。設 `RAG_INDEX_FILES_WITHOUT_TEXT=false` 就改回入庫失敗。

入庫只會用到 embedding 模型，不需要聊天模型。

#### PDF 怎麼讀

預設（`RAG_PDF_READER=layout`）用 Poppler 的 `pdftohtml -xml` 取得每段文字在頁面上的位置、字級和粗細，再依版面整理：

- 同一高度的文字依左右順序接成一行；行內間距很大的地方是表格的欄位，以「 | 」分開，表格每一列各占一行。
- 行距和左邊界維持段落的樣子，就接成同一段；行距明顯變大或左邊界差很多，就是新的一段。
- 以字數最多的字級當內文。明顯比內文大的行，或內文不是粗體時單獨一行的粗體短句，才算標題，層級依字級由大到小排。「一、」「第一章」這類編號只在單獨成行時才算，「1.1」還要是粗體或比較大，所以表格裡的「6.2 kg」不會被當成章節。
- 雙欄排版先讀完左欄再讀右欄。
- 每頁同一位置重複出現的頁首頁尾（公司名、文件編號列、頁碼）不放進內文。
- 明顯斜放（約 40 度以上）或直立的中文字，以及壓在其他文字上的淺色大字（「機密」「草稿」這類浮水印），不放進內文，單頁的文件也一樣。只斜一點的字和字距緊縮的字分不出來，會照樣讀進來；封面色塊上的白色大標題底下沒有別的字，也會保留。

沒有 `pdftohtml`、讀取失敗，或讀不到任何文字（例如掃描檔）時，會改用 `pdftotext` 讀純文字，再依文字的樣子猜標題和接行。設成 `RAG_PDF_READER=text` 就一律用這個方式。

圖片裡的字（例如產品圖上的螢幕數字）在 PDF 裡如果是文字，會被讀進來，但會自成一段，不會接到前後的句子。

### 查詢流程

1. 請模型從問題裡挑出關鍵字（只挑問題裡原本就有的詞），另外用規則找出代碼（料號、表單編號這類）。
2. 分兩路找資料：一路只看向量相似度；另一路先篩出內文或檔名含有關鍵字的段落，再從中挑最相似的。
3. 兩路的結果合併後排序：含有代碼的排最前面，接著看命中幾個關鍵字，最後才比相似度。
4. 排在前面的幾段如果都來自同一份文件，就把整份短文件或整個章節一起交給模型。問題是「有哪些」「列出」這類時，給的範圍會更大。
5. 之前有人確認過類似問題的答案，就把那個答案放在最前面。
6. 交給聊天模型回答。

## 需求

| 項目 | 需求 | 說明 |
|---|---|---|
| PHP | 8.2 以上 | 要有 `curl`、`json`、`mbstring`。建議裝 `intl`：PDF 字型裡的相容漢字（U+F900 起那一區）要靠它轉回一般漢字 |
| Laravel | 12 | |
| Qdrant | 1.10 以上 | 目前只支援這個向量資料庫 |
| 模型服務 | 相容 OpenAI API | 用來跑下面兩種模型，Ollama、vLLM、LM Studio、OpenAI 都可以。兩種模型可以放在同一個服務，也可以分開 |
| 聊天模型 | 能用繁體中文回答 | 負責回答問題和挑關鍵字。預設是 `llama3` |
| Embedding 模型 | 一定要支援中文 | 負責把段落和問題轉成向量。預設是 `bge-m3` |
| 資料庫 | Laravel 支援的都可以 | 用來存問答記錄 |
| Poppler | 建議安裝 | 讀 PDF 版面用的 `pdftohtml`、讀純文字用的 `pdftotext`，和把掃描檔轉成圖片的 `pdftoppm` |

Embedding 模型一定要選支援中文的。只支援英文的模型（例如 `nomic-embed-text`）分不出兩句中文的差別，會找不到資料。

## 使用

### 安裝

```bash
composer require lzhx00/laravel-rag-core
```

```bash
php artisan migrate
```

```bash
php artisan rag:install
```

`migrate` 會建立 `rag_queries` 資料表，用來存問答記錄。沒跑的話還是可以問答，只是不會有記錄編號，也就沒辦法回報答案對錯。

從 0.2 升級到 0.3 時：

- 再跑一次 `migrate`，加上 `verified_question` 欄位。
- 把所有文件重新入庫。0.3 改了 PDF 的讀法，也把檔名加進每一段的向量，舊的段落不會自己更新。

`rag:install` 會建立放文件用的資料夾 `storage/app/documents`。

### 準備環境

套件需要 Qdrant 和一個模型服務。電腦上還沒有的話，可以用 Docker 把它們跑起來。前提是：

- Docker 和 Docker Compose。
- 至少 12 GB 的硬碟空間。Ollama 的映像檔約 5 GB，兩個預設的模型加起來約 6 GB。
- 要讓模型回答得夠快，需要 NVIDIA 顯示卡（記憶體 8 GB 以上），並且裝好 NVIDIA Container Toolkit。沒有顯示卡也能跑，只是回答一題可能要等上幾分鐘。
- Mac 上的 Docker 用不到顯示卡。用 Mac 的話，建議 Ollama 直接裝在電腦上，Docker 只用來跑 Qdrant。

範例檔在套件的 `docs/examples/docker-compose.yml`，先複製到專案裡：

```bash
cp vendor/lzhx00/laravel-rag-core/docs/examples/docker-compose.yml docker-compose.rag.yml
```

已經有 Ollama，只需要 Qdrant：

```bash
docker compose -f docker-compose.rag.yml up -d
```

連 Ollama 一起啟動，並自動下載預設的兩個模型（`llama3` 和 `bge-m3`）：

```bash
docker compose -f docker-compose.rag.yml --profile ollama up -d
```

模型要下載一段時間。可以這樣看進度，看到它結束就代表下載好了：

```bash
docker compose -f docker-compose.rag.yml logs -f ollama-models
```

要用顯示卡的話，打開 `docker-compose.rag.yml`，照裡面的說明把 `ollama` 底下那幾行開頭的 `#` 拿掉，再重新啟動。

### 設定

設定寫在專案的 `.env`。下面是最常需要改的幾項和它們的預設值；用上面的 Docker 範例把服務跑起來的話，預設值就能直接用。

```dotenv
# 聊天模型：服務的位址、金鑰（不需要就留空）、模型名稱
CHAT_BASE_URL=http://localhost:11434/v1
CHAT_API_KEY=
CHAT_MODEL=llama3

# Embedding 模型：服務的位址、金鑰、模型名稱
EMBED_BASE_URL=http://localhost:11434/v1
EMBED_API_KEY=
EMBED_MODEL=bge-m3

# Qdrant：位址、金鑰、embedding 模型的維度、預設要用的 collection 名稱
QDRANT_BASE_URL=http://localhost:6333
QDRANT_API_KEY=
QDRANT_VECTOR_SIZE=1024
VECTOR_COLLECTION=rag

# 放文件的資料夾：入庫時只寫檔名，就會到這裡找
RAG_DOCUMENTS_DIR=storage/app/documents
```

要注意的地方：

- **換 embedding 模型時，`QDRANT_VECTOR_SIZE` 要改成新模型的維度**，而且要把資料清掉重新入庫。`bge-m3` 是 1024。
- **一次交給模型多少資料，要配合模型的上下文長度。** 預設是 2,500 字（`RAG_MAX_CONTEXT_CHARS`），一般的模型不用另外調整就放得下。

想讓模型一次看到更多資料，要先確認它的上下文夠長，再把 `RAG_MAX_CONTEXT_CHARS` 調高。上下文長度是在模型服務那邊決定的，套件沒辦法指定。以 Ollama 為例，載入模型時預設只給 4,096 tokens，提示詞超過的部分會被直接截掉，而且不會有任何錯誤訊息。要加長的話，可以拿原本的模型另外建立一個上下文比較長的版本，再把 `CHAT_MODEL` 改成新的名稱：

```bash
curl http://localhost:11434/api/create -d '{"model": "新模型的名稱", "from": "原本的模型", "parameters": {"num_ctx": 8192}}'
```

資料也不是給越多越好。模型比較小的時候，一次給太多段反而容易漏看答案。

其他可以調整的項目列在[所有設定](#所有設定)。

### 會思考的模型

qwen3、gpt-5 這類模型會先「思考」再回答。思考的內容不會出現在答案裡，但會算進回答的長度上限（`max_tokens`），在 Ollama 上也會佔用模型的上下文。

- **挑關鍵字這類短的輔助呼叫，預設關掉思考**（`CHAT_KEYWORD_REASONING_EFFORT=none`）。它們的長度上限很小，讓模型思考的話，額度會在寫出答案前就用完。
- **回答本身預設不指定**（`CHAT_REASONING_EFFORT` 空白），由模型自己決定。要依文件規則計算的問題，思考常常能讓答案更準；嫌太慢或上下文不夠時，可以設成 `low` 或 `none`。
- 不認得這個參數的服務，或不會思考的模型（例如 Ollama 上的 `llama3` 收到 `low`）會回錯誤。套件遇到這種錯誤會拿掉參數重送一次，之後同一個模型就不再送。
- 模型把額度全用在思考、一個字都沒寫時，錯誤訊息會直接說明是這個原因，不會只說「答案是空的」。

專案自己呼叫聊天模型做輔助工作（例如改寫追問）時，可以每次指定：

```php
use Lzhx00\RagCore\LLM\LLMClient;

$text = app(LLMClient::class)->chat($messages, [
    'max_tokens'       => 200,
    'reasoning_effort' => app(LLMClient::class)->keywordReasoningEffort(),   // 預設是 'none'；也可以直接寫 'none'
]);
```

`chat()` 的選項還有 `model`、`temperature`，以及 `extra`（其他要原樣送出的欄位，例如 `['top_p' => 0.9]`）。沒有給 `reasoning_effort` 時用 `CHAT_REASONING_EFFORT`；給 `null` 就不送。

### 用指令試試看

裝好之後可以先用指令試：把一份文件放進 `storage/app/documents`，入庫之後問一個問題。檔案放在別的地方的話，改成寫完整路徑就可以。

```bash
php artisan rag:ingest 員工手冊.pdf --collection=test
```

```bash
php artisan rag:query "病假一年可以請幾天？" --collection=test --sources
```

### 在程式裡使用

查詢、邊產生邊輸出、上傳檔案的完整範例放在套件的 `docs/examples/RagController.php`。

#### 入庫

```php
use Lzhx00\RagCore\Ingest\IngestService;

public function store(Request $request, IngestService $ingest)
{
    $file = $request->file('file');

    $result = $ingest->ingestFile($file->getRealPath(), 'hr_docs', $file->getClientOriginalName());

    $result->passages;   // 存了幾段
    $result->replaced;   // 換掉了幾段舊的
    $result->warnings;   // 可能有缺漏的地方，例如 OCR 有某一頁沒讀到字
    $result->fileOnly;   // true：讀不到任何文字，只存了一筆檔名紀錄
}
```

`ingestFile()` 的參數：

| 參數 | 說明 |
|---|---|
| 第一個：檔案的位置 | 可以寫完整路徑，也可以只寫檔名，見下方說明 |
| 第二個：collection | 要存進哪一個 collection |
| 第三個：文件的名稱 | 可以不給，不給就用檔名。檔案類型是看這個名稱判斷的 |

檔案的位置有兩種寫法：

- **完整路徑。** 使用者上傳的檔案會先放在系統的暫存資料夾，這時就給完整路徑，像上面的 `$file->getRealPath()`。暫存檔沒有原本的檔名，所以要用第三個參數把檔名傳進去。
- **只寫檔名。** 會到預設資料夾 `storage/app/documents` 找，適合自己事先放好的檔案：

```php
$ingest->ingestFile('員工手冊.pdf', 'hr_docs');
```

- 文件是用名稱來認的。同一個名稱再入庫一次，就會換掉舊的。
- 文件很長的時候入庫要花一點時間，掃描檔要跑 OCR 會更久。正式上線時建議丟到佇列裡跑。
- 同一個 collection 一次只能有一個入庫在跑，其他的會收到 `CollectionBusyException`。

支援的檔案：`txt`、`md`、`pdf`、`docx`、`xls`、`xlsx`。開啟 OCR 之後還可以處理圖檔（`png`、`jpg`、`jpeg`、`bmp`、`webp`、`tif`、`tiff`）。

要看 collection 裡有哪些文件：

```php
$ingest->listDocuments('hr_docs');
// [
//     ['name' => '員工手冊.pdf', 'passages' => 42],
//     ['name' => '請假規定.docx', 'passages' => 8],
// ]
```

每一筆是文件的名稱和它存了幾段，照名稱排序。

要移除文件：

```php
$ingest->removeDocument('員工手冊.pdf', 'hr_docs');   // 回傳刪掉了幾段
$ingest->clearCollection('hr_docs');                  // 把整個 collection 清空
```

#### 問答

```php
use Lzhx00\RagCore\Rag\RagService;

$answer = $rag->query('病假一年可以請幾天？', 'hr_docs');

$answer->text;      // 答案
$answer->found;     // 文件裡有沒有找到答案
$answer->sources;   // 模型實際看到的資料
$answer->files();   // 用到了哪些文件
$answer->id;        // 這次問答的編號，回報答案對錯時要用
$answer->toArray(); // 轉成陣列，方便回傳 JSON
```

`sources` 裡的每一筆有這些欄位：

| 欄位 | 內容 |
|---|---|
| `file` | 文件名稱 |
| `section` | 所在的章節 |
| `text` | 內容 |
| `similarity` | 和問題的相似度 |
| `scope` | 這筆資料的範圍：`passage` 單一段落、`document` 整份文件、`section` 整個章節、`neighbours` 前後幾段、`verified_answer` 之前確認過的答案 |
| `metadata` | 入庫時存的其他欄位。`metadata['chunk_type']` 是 `file` 時，代表找到的是沒有文字的檔案，只有檔名（介面可以改顯示檔案或縮圖）。交給模型的資料裡有這種紀錄時，提示詞會告訴模型回答檔名；答案提到了這個檔名，`found` 就是 `true` |

要顯示答案的出處，請用 `sources`。模型自己在答案裡寫的出處不一定正確。

交給模型的每一段資料，標題寫的是「文件名稱 › 章節」，不是編號；嚴謹模式也會要求模型照這個寫法標明依據。所以答案裡出現的出處（例如「員工手冊.docx › 第三章 請假規定」），對得上 `sources` 裡的 `file` 和 `section`，不會出現使用者看不到的「段落 3」。

一邊產生一邊輸出：

```php
$answer = $rag->stream($question, 'hr_docs', function (string $text) {
    echo $text;   // 每產生一小段就會呼叫一次
});
```

只找資料，不產生答案：

```php
$sources = $rag->retrieve($question, 'hr_docs');   // 格式和 $answer->sources 一樣
```

#### 問答的選項

第三個參數可以調整這一次問答的行為，第四個參數可以帶入先前的對話：

```php
use Lzhx00\RagCore\Rag\QueryOptions;

$answer = $rag->query(
    $question,
    'hr_docs',
    new QueryOptions(mode: 'strict', topK: 8),
    history: [
        ['role' => 'user', 'content' => '病假可以請幾天？'],
        ['role' => 'assistant', 'content' => '全年以 30 天為限。'],
    ],
);
```

選項也可以用陣列傳，例如 `['mode' => 'strict', 'top_k' => 8]`。名稱打錯會直接報錯，不會被忽略。

| 用物件時的名稱 | 用陣列時的名稱 | 沒給的時候 | 說明 |
|---|---|---|---|
| `mode` | `mode` | `strict` | 回答的方式，見下表 |
| `topK` | `top_k` | `RAG_TOP_K` | 最多交給模型幾段資料 |
| `maxContextChars` | `max_context_chars` | `RAG_MAX_CONTEXT_CHARS` | 交給模型的資料總字數上限 |
| `minScore` | `min_score` | `RAG_MIN_SCORE` | 沒有命中關鍵字的段落，相似度要到多少才會被採用 |
| `temperature` | `temperature` | 0.7 | 數字越低，回答越固定 |
| `maxTokens` | `max_tokens` | 自動 | 模型一次最多寫多長 |
| `useVerified` | `use_verified` | `true` | 要不要參考確認過的答案 |
| `log` | `log` | `true` | 要不要留下這次問答的記錄 |

| `mode` | 回答的方式 |
|---|---|
| `strict` | 只照文件回答，找不到就說找不到。問題需要時，可以依文件寫明的規則和數字計算（例如依年資級距算特休天數），並寫出算式；不會自己補前提（把兩件不同的事當成同一件），也不會主動舉例 |
| `creative` | 可以多做說明，但不會編造文件裡沒有的內容；依文件寫明的規則和數字算出來的結果不算編造 |
| `adaptive` | 用自己的話解釋；文件裡找不到也會試著回答 |

#### 回報答案對錯

系統每回答一次都會留下記錄，並附上一個編號。答案對不對，可以拿這個編號回報：

```php
use Lzhx00\RagCore\Rag\RagFeedback;

$feedback->markCorrect($answer->id);                      // 答對了
$feedback->correct($answer->id, '全年以 30 天為限。');     // 答錯了，順便補上正確答案
$feedback->markWrong($answer->id, '漏了證明文件的規定');   // 答錯了；第二個參數是備註，可以不填
$feedback->retract($answer->id);                          // 取消先前的回報
```

被回報為答對、或是補上正確答案的問答，之後有人問到類似的問題時，系統會優先拿它來參考。

預設是拿當時的問題去配對。當時的問題不適合拿來配對時（例如追問「那要多久？」本身沒有主詞，或是專案改寫追問時改壞了），可以另外指定一個問題：

```php
$feedback->markCorrect($answer->id, question: '新進人員的試用期多久？');
$feedback->correct($answer->id, '試用期三個月。', question: '新進人員的試用期多久？');
```

指定的問題存在 `rag_queries.verified_question`，原本的問題照樣留在 `question`。之後再回報一次而沒有指定，就回到用原本的問題配對。

- 怎樣才算「類似」，用 `RAG_VERIFIED_MIN_SCORE` 調整，數字越高越嚴格。
- 問題裡的代碼不一樣就不算類似。問 E-101 的時候，不會拿 E-205 的答案來用。
- 問題裡的數字不一樣也不算類似。問「滿 8 年」的時候，不會拿「滿 7 年」的答案來用。「7」和「七年」的「七」算同一個數字，「13,500」和「13500」也是。只有一邊有數字也不算（例如「2026 年中秋節」和「中秋節」），寧可這次不參考，也不要拿錯答案。
- 文件更新或刪除之後，當初根據那份文件確認的答案會自動停用，避免沿用舊資料。再回報一次就會恢復。
- 套件不管是誰回報的，呼叫了就算數。誰可以回報、要不要先審核，請在自己的專案裡控管。

#### 把文件分開管理

套件只用 collection 來區分文件。不同部門、不同權限的文件，放進不同的 collection，查詢時指定要查哪一個就好。

#### 出錯的時候

執行過程中出的錯，丟出的例外都繼承 `Lzhx00\RagCore\Exceptions\RagException`，可以一次接住，也可以分開處理：

| 例外 | 什麼時候會遇到 |
|---|---|
| `DocumentException` | 文件本身不能用：格式不支援、檔案損壞。讀不到任何文字（包括沒開 OCR 的圖檔和掃描檔）時，只有 `RAG_INDEX_FILES_WITHOUT_TEXT=false` 才會丟出它的子類別 `NoTextException`，否則照常入庫一筆檔名紀錄 |
| `ServiceException` | 模型或 Qdrant 連不上、逾時，或回了錯誤 |
| `CollectionNotFoundException` | 查詢、列出文件或移除文件時，指定的 collection 不存在 |
| `CollectionBusyException` | 這個 collection 正在入庫 |

```php
use Lzhx00\RagCore\Exceptions\DocumentException;
use Lzhx00\RagCore\Exceptions\RagException;

try {
    $result = $ingest->ingestFile($path, 'hr_docs', $name);
} catch (DocumentException $e) {
    // 這份文件有問題，換一份或修好再試
} catch (RagException $e) {
    // 其他狀況，多半是服務沒開或設定不對，訊息裡會寫是哪一個
}
```

入庫失敗時，寫到一半的資料會收回；同名文件如果之前入庫過，舊的內容會原封不動留著。

傳進來的參數本身不對（問題是空的、collection 名稱有空白或斜線、選項填錯），丟的是 PHP 內建的 `InvalidArgumentException`。

## 指令

| 指令 | 用途 |
|---|---|
| `php artisan rag:install` | 建立放文件用的資料夾。安裝時跑一次就好 |
| `php artisan rag:ingest 檔名` | 入庫一個檔案 |
| `php artisan rag:ingest` | 不寫檔名時，把預設資料夾裡的檔案全部入庫 |
| `php artisan rag:query "問題"` | 問一個問題 |
| `php artisan rag:list` | 列出 collection 裡有哪些文件，以及各存了幾段 |
| `php artisan rag:remove 文件名稱` | 把一份文件的所有資料從 collection 裡刪掉。名稱要和入庫時的一樣，可以先用 `rag:list` 查 |
| `php artisan rag:feedback 編號` | 回報某一次的答案對或錯 |
| `php artisan rag:eval` | 用題庫檢查答案，見[用題庫檢查答案品質](#用題庫檢查答案品質) |

預設資料夾是 `storage/app/documents`，可以用 `RAG_DOCUMENTS_DIR` 換成別的。檔名會先到這個資料夾找，找不到再從目前所在的位置找。寫完整路徑，或是用 `./`、`../` 開頭的路徑，就直接用那個路徑。

可以加的選項：

| 選項 | 用在哪個指令 | 說明 |
|---|---|---|
| `--collection=名稱` | 全部 | 要用哪一個 collection。不寫就用 `.env` 的 `VECTOR_COLLECTION` |
| `--name=名稱` | `rag:ingest 檔名` | 文件要用什麼名稱存。不寫就用檔名 |
| `--clear` | `rag:ingest` | 入庫前先把 collection 清空。會先問一次確認，再加上 `--force` 就不問 |
| `--sources` | `rag:query` | 在答案後面列出用到的資料 |
| `--mode=方式` | `rag:query` | 回答的方式：`strict`（預設）、`creative`、`adaptive` |
| `--top-k=數字` | `rag:query`、`rag:eval` | 最多交給模型幾段資料 |
| `--min-score=數字` | `rag:query` | 沒有命中關鍵字的段落，相似度要到多少才會被採用 |
| `--no-stream` | `rag:query` | 等答案全部產生完再一次顯示 |
| `--correct` | `rag:feedback` | 答對了 |
| `--wrong` | `rag:feedback` | 答錯了 |
| `--answer="正確答案"` | `rag:feedback` | 答錯了，並補上正確答案 |
| `--retract` | `rag:feedback` | 取消先前的回報 |
| `--note="備註"` | `rag:feedback` | 附上備註 |
| `--question="問題"` | `rag:feedback` | 搭配 `--correct` 或 `--answer`：用這個問題配對，不用當時的問題 |

`rag:feedback` 的 `--correct`、`--wrong`、`--answer`、`--retract` 一次只能用一個。

## 所有設定

都是寫在 `.env`。沒寫的就用預設值。

**模型**

| 設定 | 預設 | 說明 |
|---|---|---|
| `CHAT_BASE_URL` | `http://localhost:11434/v1` | 聊天模型服務的位址 |
| `CHAT_API_KEY` | 空 | 服務需要金鑰時才填 |
| `CHAT_MODEL` | `llama3` | 聊天模型的名稱 |
| `CHAT_KEYWORD_MODEL` | 和 `CHAT_MODEL` 相同 | 挑關鍵字用的模型 |
| `CHAT_REASONING_EFFORT` | 空（不送） | 會思考的模型回答前要想多少：`none`、`low`、`medium`、`high`。空的就不送，由模型自己決定 |
| `CHAT_KEYWORD_REASONING_EFFORT` | `none` | 挑關鍵字這類短的輔助呼叫要想多少。預設關掉思考，見[會思考的模型](#會思考的模型) |
| `CHAT_TIMEOUT` | 300 | 等模型回應最多等幾秒；串流時是指這麼久都沒收到新內容才放棄 |
| `EMBED_BASE_URL` | `http://localhost:11434/v1` | Embedding 模型服務的位址 |
| `EMBED_API_KEY` | 空 | 服務需要金鑰時才填 |
| `EMBED_MODEL` | `bge-m3` | Embedding 模型的名稱 |

**Qdrant**

| 設定 | 預設 | 說明 |
|---|---|---|
| `QDRANT_BASE_URL` | `http://localhost:6333` | Qdrant 的位址 |
| `QDRANT_API_KEY` | 空 | Qdrant 有設金鑰時才填 |
| `QDRANT_VECTOR_SIZE` | 1024 | Embedding 模型輸出的維度，要和模型一致 |
| `VECTOR_COLLECTION` | `rag` | 指令沒有指定 `--collection` 時用哪一個 |

**找資料和回答**

| 設定 | 預設 | 說明 |
|---|---|---|
| `RAG_TOP_K` | 15 | 一個問題最多交給模型幾段資料 |
| `RAG_MAX_CONTEXT_CHARS` | 2500 | 交給模型的資料總字數上限，不能超過聊天模型的上下文 |
| `RAG_MIN_SCORE` | 0（不啟用） | 沒有命中關鍵字的段落，相似度要到多少才會被採用 |
| `RAG_KEYWORD_SEARCH` | true | 要不要用關鍵字找資料。關掉就只看向量相似度 |
| `RAG_EXPAND_CONTEXT` | true | 找到段落之後，要不要把整份短文件或整個章節一起交給模型 |

**問答記錄和回報**

| 設定 | 預設 | 說明 |
|---|---|---|
| `RAG_LOG_QUERIES` | true | 要不要記錄每次問答 |
| `RAG_VERIFIED_ANSWERS` | true | 要不要拿確認過的答案來參考 |
| `RAG_VERIFIED_MIN_SCORE` | 0.84 | 新問題要和確認過的問題多像，才會拿那個答案來參考。數字或代碼不同的問題不管多像都不算。用 bge-m3 量過：0.84 時換句話說的問題 33 組配到 29 組、不同的問題 32 組誤配 2 組；0.88 時配到 22 組、誤配同樣 2 組 |

**入庫**

| 設定 | 預設 | 說明 |
|---|---|---|
| `RAG_CHUNK_CHARS` | 400 | 每一段大約切成幾個字 |
| `RAG_OUTLINE` | true | 要不要替有章節的文件多存一段目錄 |
| `RAG_INDEX_FILES_WITHOUT_TEXT` | true | 讀不到任何文字的檔案，要不要存一筆只有檔名的紀錄。關掉的話這種檔案會入庫失敗 |
| `EXCEL_ROW_MAX_CHARS` | 1500 | Excel 每一列最多保留幾個字 |
| `EXCEL_SUMMARY_MAX_CHARS` | 2000 | Excel 每張工作表的摘要最多幾個字 |
| `RAG_INGEST_LOCK_WAIT` | 10 | 同一個 collection 有別的入庫在跑時，最多等幾秒 |
| `RAG_PDF_READER` | `layout` | PDF 怎麼讀：`layout` 依版面（字級、粗體、位置）整理，`text` 只讀純文字。見 [PDF 怎麼讀](#pdf-怎麼讀) |
| `PDFTOHTML_BIN` | `pdftohtml` | `pdftohtml` 的位置。系統找不到的時候填完整路徑；留空就改用 `pdftotext` |
| `PDFTOTEXT_BIN` | `pdftotext` | `pdftotext` 的位置。系統找不到的時候填完整路徑 |
| `RAG_DOCUMENTS_DIR` | `storage/app/documents` | 預設資料夾。入庫時只寫檔名，就會到這裡找 |

OCR 的設定列在 [OCR](#ocr) 那一節。

## 用題庫檢查答案品質

換了模型、改了設定或更新文件之後，想知道答案有沒有變好或變壞，可以準備一份題庫讓系統全部答一遍，看有幾題答對：

```bash
php artisan rag:eval --collection=hr_docs --file=questions.json
```

題庫要自己準備。它是一個 JSON 檔，每題寫一個問題，以及正確的答案裡一定會出現的文字（通常是數字、名稱、代碼）：

```json
[
    {"question": "病假一年可以請幾天？", "expect": ["30"], "evidence": ["全年以 30 天為限"]},
    {"question": "今年尾牙辦在哪裡？", "expect": [], "found": false}
]
```

| 欄位 | 用途 |
|---|---|
| `expect` | 答案裡一定要出現的文字 |
| `found` | 寫 `false` 代表文件裡本來就沒有答案，系統應該要回答找不到 |
| `evidence` | 要答對這一題，模型必須看到的原文片段。搭配 `--retrieval` 使用 |
| `not` | 答案裡不能出現的文字，例如題目沒問卻自己舉的例子、沒有根據的推論用語 |

| 選項 | 作用 |
|---|---|
| 不加選項 | 讓模型回答，再檢查答案 |
| `--retrieval` | 不讓模型回答，只看 `evidence` 有沒有出現在找到的資料裡。可以分辨是「沒找到資料」還是「找到了但答錯」 |
| `--output=結果.json` | 把每一題的答案和結果存成檔案 |
| 不加 `--file` | 把這個 collection 裡確認過的問題重新問一遍，看當初用到的文件有沒有被找到 |
| `--judge` | 搭配「不加 `--file`」使用，另外請聊天模型判斷新的答案和確認過的答案是不是同一個意思 |

用題庫檢查的時候，系統不會參考確認過的答案，也不會留下問答記錄。

## OCR

圖檔，以及 PDF 裡沒有文字的頁面（整份都是掃描的，或是夾在文件裡的掃描頁），要靠 OCR 才讀得到字。用 `OCR_DRIVER` 選擇要用哪一種：

| `OCR_DRIVER` | 做法 | 需要準備 |
|---|---|---|
| `none`（預設） | 不做 OCR。圖檔和整份掃描的 PDF 只存一筆檔名紀錄，並在 `warnings` 說明要開 OCR 才讀得到內容（`RAG_INDEX_FILES_WITHOUT_TEXT=false` 時改成拒絕入庫）；PDF 只有部分頁面沒有文字時照常入庫，並在 `warnings` 列出是哪幾頁 | 不需要 |
| `vision` | 用視覺模型辨識，預設是 `glm-ocr`。比較準，但一頁要幾十秒 | 模型服務上要有 OCR 模型；建議裝 PHP 的 `gd` 擴充 |
| `tesseract` | 用本機的 Tesseract。一頁幾秒，但錯字比較多 | 安裝 Tesseract 和 `chi_tra` 語言檔。另外有 `osd` 語言檔（通常會跟著 Tesseract 一起裝好）時，橫放或上下顛倒的頁會先轉正再辨識；沒有的話照原樣辨識，並在 `warnings` 提醒 |
| 類別名稱 | 用自己寫的引擎，實作 `Lzhx00\RagCore\Ocr\OcrEngine` 即可 | 看引擎而定 |

PDF 要做 OCR 還需要 Poppler 的 `pdftoppm`。PDF 是一頁一頁判斷的：有文字的頁直接讀，幾乎沒有字的頁（不到 20 個字）才送去 OCR，所以整頁都是圖片的頁也會被送去辨識。

如果有哪一頁沒讀到字、被模型截斷，或辨識失敗，會列在入庫結果的 `warnings` 裡。

OCR 的設定：

| 設定 | 預設 | 用在 | 說明 |
|---|---|---|---|
| `OCR_DRIVER` | `none` | 全部 | 用哪一種 OCR |
| `OCR_TIMEOUT` | 300 | 全部 | 每一頁最多等幾秒 |
| `PDFTOPPM_BIN` | `pdftoppm` | PDF | `pdftoppm` 的位置。系統找不到的時候填完整路徑 |
| `OCR_PDF_DPI` | 200 | PDF | 把 PDF 的頁面轉成圖片時的解析度 |
| `OCR_MODEL` | `glm-ocr` | `vision` | OCR 模型的名稱 |
| `OCR_BASE_URL` | 和 `CHAT_BASE_URL` 相同 | `vision` | OCR 模型服務的位址 |
| `OCR_API_KEY` | 和 `CHAT_API_KEY` 相同 | `vision` | 服務需要金鑰時才填 |
| `OCR_PROMPT` | `Text Recognition:` | `vision` | 連同圖片一起送給模型的指示。預設值是 `glm-ocr` 用的 |
| `OCR_MAX_TOKENS` | 4096 | `vision` | 模型一頁最多寫多長 |
| `OCR_IMAGE_WIDTH` | 1000 | `vision` | 圖片比這個寬就先縮小再送。圖片太大模型會讀不完 |
| `TESSERACT_BIN` | `tesseract` | `tesseract` | Tesseract 的位置 |
| `TESSERACT_LANG` | `chi_tra+eng` | `tesseract` | 要辨識的語言，用 `+` 連接。`chi_tra` 是繁體中文 |
| `TESSERACT_DATA_DIR` | 空 | `tesseract` | 語言檔不在 Tesseract 預設的資料夾時，填它所在的資料夾（`osd` 也要放在裡面） |
