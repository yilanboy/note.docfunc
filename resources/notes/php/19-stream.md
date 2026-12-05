---
date: '2026-12-05'
tags: [php]
---

# 透過自訂 Stream Wrapper 看懂 `file_get_contents()` 底層做了什麼

平常在 PHP 裡讀取檔案，最常見的寫法就是一行 `file_get_contents()`：

```php
$content = file_get_contents('hello.txt');
```

表面上只呼叫了一個函式，但 PHP 底層其實走了一套完整的 **Streams 抽象層**——不管是本地檔案（`file://`）、HTTP 請求（`http://`）、記憶體緩衝區（`php://memory`）還是壓縮檔（`compress.zlib://`），都是由對應的 **Stream Wrapper** 統一處理。

PHP 允許我們透過 `stream_wrapper_register()` 註冊自訂的協定（protocol scheme）。利用這個機制，我們可以寫一個「側錄用」的 `DebugStreamWrapper`，把 `file_get_contents()` 背後真正做的每一步操作全部印出來。

---

## 實驗：用 `DebugStreamWrapper` 側錄 `file_get_contents()`

假設同目錄下有一個 `hello.txt`，內容共 13 bytes（`Hello World!\n`）：

```text
Hello World!
```

接著撰寫 `main.php`，註冊一個自訂的 `debug://` 協定，並把所有操作轉交給真實的檔案函式（`fopen`、`fstat`、`fread`、`feof`、`fclose`），同時印出每次呼叫的紀錄：

```php
<?php

stream_wrapper_register('debug', DebugStreamWrapper::class);

$content = file_get_contents('debug://hello.txt');

echo $content;

class DebugStreamWrapper
{
    /** @var resource|null PHP 會在建立 wrapper 時自動注入，PHP 8.2+ 需明確宣告避免 dynamic property 警告 */
    public $context;

    /** @var resource|false */
    private $stream;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        echo "stream_open: {$path}, {$mode}, {$options}, {$opened_path}" . PHP_EOL;

        $file = __DIR__ . '/' . str_replace('debug://', '', $path);
        $this->stream = fopen($file, $mode);

        return $this->stream !== false;
    }

    public function stream_stat(): array|false
    {
        echo 'stream_stat()' . PHP_EOL;

        return fstat($this->stream);
    }

    public function stream_read(int $count): string|false
    {
        $data = fread($this->stream, $count);
        echo "stream_read(count: {$count}) => " . strlen((string) $data) . ' bytes' . PHP_EOL;

        return $data;
    }

    public function stream_eof(): bool
    {
        $eof = feof($this->stream);
        echo 'stream_eof() => ' . ($eof ? 'true' : 'false') . PHP_EOL;

        return $eof;
    }

    public function stream_close(): void
    {
        echo 'stream_close()' . PHP_EOL;

        fclose($this->stream);
    }
}
```

執行 `php main.php` 後，會看到以下輸出：

```text
stream_open: debug://hello.txt, rb, 0,
stream_stat()
stream_read(count: 8192) => 13 bytes
stream_eof() => true
stream_read(count: 8192) => 0 bytes
stream_eof() => true
stream_close()
Hello World!
```

---

## `file_get_contents()` 的完整執行流程

從輸出結果可以看到，`file_get_contents('debug://hello.txt')` 底層實際走過了以下五個階段：

```text
file_get_contents('debug://hello.txt')
  │
  ├─ 1. stream_open('debug://hello.txt', 'rb', 0)   ──▶ fopen() 開啟串流
  ├─ 2. stream_stat()                               ──▶ fstat() 查詢檔案資訊
  ├─ 3. 讀取迴圈（持續讀取直到回傳 0 bytes）：
  │      ├─ 第 1 輪：stream_read(8192) => 13 bytes  ──▶ fread() 分塊讀取
  │      │           stream_eof()      => true      ──▶ 引擎同步 eof 旗標
  │      └─ 第 2 輪：stream_read(8192) => 0 bytes   ──▶ fread() 確認沒有更多資料
  │                  stream_eof()      => true      ──▶ 引擎同步 eof 旗標
  └─ 4. stream_close()                              ──▶ fclose() 關閉串流並釋放資源
```

如果把這段操作攤開成等價的 PHP 檔案操作，大致上就是：

```php
$stream = fopen(__DIR__ . '/hello.txt', 'rb');
fstat($stream);

$content = '';
while (($chunk = fread($stream, 8192)) !== '' && $chunk !== false) {
    $content .= $chunk;
}

fclose($stream);
```

各步驟與底層系統呼叫（syscall）的對應關係如下：

| Wrapper 方法     | PHP 檔案函式 | POSIX / Linux 底層概念 | 主要目的                                        |
| ---------------- | ------------ | ---------------------- | ----------------------------------------------- |
| `stream_open()`  | `fopen()`    | `open()` / `openat()`  | 向作業系統申請開啟檔案並取得 File Descriptor    |
| `stream_stat()`  | `fstat()`    | `fstat()`              | 查詢已開啟檔案的 metadata（大小、類型、權限等） |
| `stream_read()`  | `fread()`    | `read()`               | 從目前游標位置分塊讀取資料到記憶體              |
| `stream_eof()`   | `feof()`     | 檢查 stream 狀態旗標   | 判斷是否已經撞到檔案結尾（End-Of-File）         |
| `stream_close()` | `fclose()`   | `close()`              | 釋放資源並把 File Descriptor 歸還給作業系統     |

接下來逐一拆解這幾個函式底層實際上到底在做些什麼。

---

## 深入解析：`fopen`、`fstat`、`fread`、`feof`、`fclose` 實際上在做什麼？

### 1. `fopen()`：建立與檔案之間的通道（而不是把檔案載入記憶體）

呼叫 `fopen($file, 'rb')` 時，PHP 會透過作業系統的 `open()` / `openat()` 系統呼叫開啟檔案，並建立一個 `php_stream` 資源回傳給程式。

這個步驟在作業系統核心做的事情包括：

1. **解析路徑與檢查權限**：確認檔案存在且目前進程有對應的讀取權限。
2. **配置 File Descriptor（檔案描述符，簡稱 fd）**：作業系統會在進程的 fd table 中分配一個整數編號，指向核心裡的 open file description。
3. **初始化檔案游標（File Offset）**：將讀取位置歸零（`offset = 0`），代表接下來要從第 0 個 byte 開始讀。

這裡有兩個很重要的細節：

- **開啟模式為什麼是 `'rb'`？**
    - `r`（read-only）：唯讀模式，游標停在檔案開頭。
    - `b`（binary）：二進位模式，告訴底層不要對換行符號做額外轉換（例如 Windows 文字模式下會自動轉換 `\r\n` 與 `\n`），確保讀出來的每一個 byte 都原封不動。
- **`fopen()` 不會把檔案內容讀進記憶體**：就算目標是一個 10 GB 的大型檔案，`fopen()` 本身也只建立了一個很小的控制結構與游標狀態，幾乎不消耗記憶體。

> 至於 `stream_open()` 的 `$options` 與 `&$opened_path`：`$options` 是位元遮罩（如 `STREAM_USE_PATH`、`STREAM_REPORT_ERRORS`），用來告知 wrapper 是否要搜尋 `include_path` 或輸出錯誤訊息；若找到實際路徑則可寫回 `&$opened_path`。

---

### 2. `fstat()`：查詢已開啟檔案的 Metadata

開啟檔案後，PHP 馬上呼叫了 `stream_stat()`（對應 `fstat($stream)`）。

`fstat()` 會直接拿剛剛開啟的 **File Descriptor** 向作業系統查詢該檔案的 **inode metadata**，回傳陣列中包含：

- `size`：檔案總大小（bytes）
- `mode`：檔案類型（一般檔案、目錄、socket、pipe 等）與權限位元
- `ino`、`dev`、`nlink`：inode 編號、裝置編號、硬連結數
- `atime`、`mtime`、`ctime`：最後存取、修改、狀態變更時間

#### 為什麼 `file_get_contents()` 讀取前要先 `fstat()`？

PHP 底層的 `file_get_contents()` 會呼叫 `_php_stream_copy_to_mem()`，先做 `fstat()` 主要有兩個目的：

1. **判斷是否可以走最佳化路徑（如 `mmap`）**  
   如果對象是真正的本地一般檔案（plain file），且知道確切大小，PHP 底層有機會使用記憶體映射（`mmap()`）或直接配置剛剛好大小的記憶體區塊，避免一邊讀一邊反覆擴充緩衝區（`realloc`）。  
   而我們自訂的 `DebugStreamWrapper` 屬於 user-space stream，無法被 `mmap()`，所以 PHP 會走通用的分塊讀取流程。
2. **預估初始緩衝區大小**  
   先知道檔案大概多大，有助於更有效率地配置接收內容的字串緩衝區。

#### `fstat()` 和 `stat()` 有什麼不同？

- `stat($path)` 是用**檔案路徑**查詢，需要重新解析一次路徑；若查詢後到真正讀取之間檔案被替換或刪除，可能產生 TOCTOU（Time-of-Check to Time-of-Use）問題。
- `fstat($stream)` 直接針對**已經開啟的 fd** 查詢，保證拿到的資訊一定屬於目前正在讀的這份檔案。

---

### 3. `fread()`：從目前游標位置分塊讀取資料

`fread($stream, $count)` 的本質是：

> **從目前的檔案游標（offset）開始，「最多」讀取 `$count` 個 bytes 到記憶體中，並將游標往前推進「實際讀到的位元組數」。**

底層對應到作業系統的 `read()` syscall（搭配 PHP stream 內部的讀取緩衝區）。有幾個關鍵行為值得特別注意：

#### 為什麼每次要求的 `$count` 都是 `8192`？

`8192` bytes（8 KiB）是 PHP 定義的預設區塊大小 `PHP_STREAM_CHUNK_SIZE`。一次讀太小會導致系統呼叫次數暴增，一次讀太大又可能浪費緩衝區記憶體，8 KiB 是兼顧效能與記憶體開銷的預設值。

#### `$count` 是「上限」，不是「保證值」

以 `hello.txt`（13 bytes）為例：

```text
檔案內容：[H][e][l][l][o][ ][W][o][r][l][d][!][\n]
位元組：   0  1  2  3  4  5  6  7  8  9 10 11  12  (EOF 在 13)
```

- **第 1 次 `fread($stream, 8192)`**：
  游標在 `0`，要求最多 8192 bytes，但檔案只有 13 bytes，於是回傳 `"Hello World!\n"`（13 bytes），同時游標移動到 `13`。
- **第 2 次 `fread($stream, 8192)`**：
  游標已經在 `13`（檔案尾端），再次嘗試讀取時沒有任何剩餘位元組，於是回傳空字串 `""`（0 bytes）。

同樣的道理，如果讀取對象是網路 socket 或 pipe，即使你要求 8192 bytes，`fread()` 也可能只回傳「目前已經抵達作業系統緩衝區的資料量」（例如 1400 bytes），因此正確的讀取方式一定是用迴圈反覆讀取，直到回傳 `""` 或 `false`。

#### 為什麼 `file_get_contents()` 會呼叫兩次 `stream_read()`？

雖然第 1 次讀取後 `stream_eof()` 已經回傳 `true`，但 `file_get_contents()` 外層的讀取迴圈是以「**讀到 `0 bytes`**」作為真正結束條件。因此：

1. 第 1 輪拿到 `13 bytes`（> 0）→ 存入結果緩衝區，繼續下一輪。
2. 第 2 輪拿到 `0 bytes`（`""`）→ 確認真的沒有資料可讀，跳出迴圈。

---

### 4. `feof()`：檢查串流的「已撞到結尾」旗標

`feof($stream)` 做的事情非常單純：**檢查 stream 內部的 EOF（End-Of-File）旗標是否為 `true`**。它本身**不會**去偷看檔案下一個 byte 是什麼。

#### 常見誤解：剛好讀完最後一個 byte 時，`feof()` 就會變 `true` 嗎？

**不一定！** 在 C 的 `stdio` 與 PHP stream 的設計中，EOF 旗標通常是「**嘗試讀取時實際撞到檔尾**」才會被設成 `true`：

- **檔案大小 13 bytes，執行 `fread($fp, 8192)`**：  
  底層想湊滿 8192 bytes，讀完 13 bytes 後繼續往後試著讀，當場撞到檔尾，所以 `feof($fp)` **立刻變成 `true`**。
- **檔案大小剛好 8192 bytes，執行 `fread($fp, 8192)`**：  
  底層剛好拿滿 8192 bytes 就停手了，**還沒撞到檔尾**，此時 `feof($fp)` 仍然是 `false`！要等到下一次 `fread($fp, 8192)` 讀到 0 bytes 時，`feof($fp)` 才會變成 `true`。

可以用一段小程式驗證這個差異：

```php
$tmp = tempnam(sys_get_temp_dir(), 'eof');
file_put_contents($tmp, str_repeat('a', 8192));

$fp = fopen($tmp, 'rb');
$d1 = fread($fp, 8192);
var_dump(strlen($d1), feof($fp)); // int(8192), bool(false)

$d2 = fread($fp, 8192);
var_dump(strlen($d2), feof($fp)); // int(0), bool(true)

fclose($fp);
unlink($tmp);
```

#### 為什麼實驗中每次 `stream_read()` 後都會緊接著出現 `stream_eof()`？

這點很容易讓人誤以為是 `file_get_contents()` 外面特地寫了一行 `feof()`，其實不是。這是 **PHP 引擎處理自訂 Stream Wrapper 的內部機制**。

在 PHP 的 C 語言底層，每個 stream 結構（`php_stream`）都有一個內部旗標 `stream->eof`：

- **原生 C stream**：底層在 `read()` 撞到檔尾時，可以直接修改 `stream->eof = 1`。
- **PHP 自訂 Stream Wrapper**：你的 `stream_read()` 只能回傳一個字串，沒辦法順便去改 PHP 引擎內部的 `stream->eof`。

因此，PHP 引擎在 `main/streams/userspace.c` 的 `php_userstreamop_read()` 裡，**每次呼叫完你的 `stream_read()` 後，都會立刻補呼叫一次你的 `stream_eof()`**，用來把狀態同步回內部的 `stream->eof` 旗標。概念上就像這樣：

```php
// PHP 引擎內部處理一次 user-space stream 讀取的邏輯
$data = $wrapper->stream_read($count);

// 每次讀取後立刻問一次 wrapper：「到結尾了嗎？」
if ($wrapper->stream_eof()) {
    $internalStream->eof = true;
}

return $data;
```

也就是說，就算你完全沒有寫 `feof()`，只寫了：

```php
$fp = fopen('debug://hello.txt', 'rb');
fread($fp, 8192);
```

`DebugStreamWrapper::stream_eof()` 一樣會被自動觸發一次；而且只要 `stream_eof()` 回傳了 `true`，PHP 把 `stream->eof` 記下來之後，後續再呼叫 `feof($fp)` 就會直接回傳 `true`，不需要再重複呼叫一次 `stream_eof()`。

---

### 5. `fclose()`：歸還 File Descriptor 與釋放資源

當讀取迴圈結束後，`file_get_contents()` 會自動呼叫 `stream_close()`（對應 `fclose($stream)`）：

1. 若為寫入模式，先將緩衝區內尚未寫入磁碟的資料刷出（flush）。
2. 呼叫作業系統的 `close()` syscall，把 File Descriptor 歸還給系統。
3. 釋放 PHP 內部為該 stream 配置的緩衝區與結構記憶體。

作業系統對每個進程能同時開啟的 File Descriptor 數量都有上限（在 Linux 可用 `ulimit -n` 查看）。用 `file_get_contents()` 時 PHP 會自動幫我們收尾，但若改用手動 `fopen()`，務必搭配 `try ... finally` 確保一定有呼叫 `fclose()`，避免發生 File Descriptor Leak。

---

## 從底層流程看實務上的意義

理解了 `file_get_contents()` 的實際運作後，很多 PHP I/O 實務建議都會變得很直覺：

1. **為什麼讀大檔案不能用 `file_get_contents()`？**  
   雖然底層一樣是每次 8192 bytes 分塊 `fread()`，但 `file_get_contents()` 會把所有分塊全部串接成**單一 PHP 字串**留在記憶體中。讀一個 500 MB 的檔案就會直接吃掉超過 500 MB 的記憶體，很容易觸發 `Allowed memory size exhausted`。  
   改用 `fopen()` 搭配 `fread()` / `fgets()` 逐塊處理，或用 `stream_copy_to_stream()` 直接把來源串流導向目標串流，記憶體就能維持在常數等級（例如幾十 KB）。
2. **想觀察更多參數（如 `$offset`）的底層行為**  
   如果呼叫 `file_get_contents('debug://hello.txt', offset: 6)`，PHP 在 `stream_open()` 之後還會呼叫 `stream_seek(int $offset, int $whence)` 來移動游標（對應 `fseek()`）。在 `DebugStreamWrapper` 中加上 `stream_seek()` 或 `__call(string $name, array $args)`，就能繼續追蹤更多串流操作。

---

## 小結

- `file_get_contents()` 不是神奇的黑盒子，底層就是一套標準的 **Stream 生命週期**：`fopen('rb')` → `fstat()` → 迴圈 `fread(8192)` 直到 `0 bytes` → `fclose()`。
- `fopen()` 只建立檔案通道與游標，不讀內容；`fstat()` 查 metadata 以利記憶體配置與最佳化；`fread()` 每次以預設 8192 bytes 分塊讀取並推進游標；`feof()` 檢查的是「是否曾撞到檔尾」的旗標；`fclose()` 則歸還 File Descriptor。
- 在自訂 Stream Wrapper 中，每次 `stream_read()` 後立刻出現 `stream_eof()`，是 PHP 引擎為了同步內部 `stream->eof` 狀態旗標而自動補呼叫的機制。

---

## 參考資料

- PHP 官方文件
- [Downstream with PHP - Tim MacDonald](https://www.youtube.com/live/VbM_o0adyoc?si=FzIgNlCWXGCF_g_A&t=18051)
