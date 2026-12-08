---
date: '2026-12-06'
tags: [php]
---

# 下載快取檔案時如何避免競爭條件（Race Condition）

## 問題是什麼？

當多行程服務（例如 PHP-FPM）剛部署完或快取剛清空時，如果同時有 20 個請求都需要用到同一份尚未快取的檔案（例如字型、圖片、報表）：

```mermaid
flowchart LR
    R1["請求 1"] --> C1["檢查檔案不存在"] --> D1["開始下載 10MB 檔案"]
    R2["請求 2"] --> C2["檢查檔案不存在"] --> D2["開始下載 10MB 檔案"]
    RN["請求 3 ... 20"] --> CN["檢查檔案不存在"] --> DN["開始下載 10MB 檔案"]

    D1 -->|"寫入"| Target["target.png<br/>（多行程同時寫入互撞！）"]
    D2 -->|"寫入"| Target
    DN -->|"寫入"| Target
```

這種現象稱為**快取雪崩 / 驚群效應（Cache Stampede / Thundering Herd）**，會造成：

1. **重複下載**：浪費頻寬、打爆上游伺服器、拉長所有請求的回應時間。
2. **檔案損毀**：多行程同時寫同一個檔案，或某個請求讀到別人寫到一半的半殘檔案。

---

## 業界常見案例

這類「**同一份資源，多請求同時進來只做一次、其餘人等結果**」的情境在業界非常常見：

| 領域                       | 實際案例                                                       | 常見做法                                                            |
| :------------------------- | :------------------------------------------------------------- | :------------------------------------------------------------------ |
| **反向代理 / CDN**         | Nginx 靜態快取過期時同時湧入大量請求                           | 開啟 `proxy_cache_lock on`，只放第 1 個請求回源站，其餘等待共享快取 |
| **動態產圖 / 縮圖服務**    | 電商商品縮圖、社群 OG 預覽圖（按需下載字型或原圖）             | 檔案鎖（`flock`）+ 暫存檔原子 `rename()`                            |
| **套件管理與容器工具**     | Composer、pnpm、Docker/Podman 並行拉取同一個套件或 image layer | 每個快取項目配對專屬 `.lock` 檔互斥下載                             |
| **大型靜態資料 / AI 模型** | 下載 GeoIP 資料庫、Hugging Face 模型權重、Playwright 瀏覽器    | 檔案鎖防止多 worker 同時拉取數百 MB 檔案                            |
| **快取重建（Redis / DB）** | 熱門資料快取失效，避免所有請求同時打穿資料庫                   | Redis 分散式鎖（`SET NX EX`）或 Go 的 `singleflight` 合併請求       |

---

## 核心觀念：`flock()` 怎麼運作？

### 1. 勸告鎖（Advisory Lock）

在 Linux / macOS 上，`flock()` 屬於**勸告鎖**——它不是「禁止別人讀取檔案內容」，而是「**讓其他同樣呼叫 `flock()` 搶這把鎖的行程排隊等待**」。

可以把 `target.png.lock` 想像成**廁所門鎖**：

- 這個 `.lock` 檔本身永遠是空的，不存任何業務資料，只用來當跨行程之間約定好的鎖頭。
- 當行程 A 呼叫 `flock($lock, LOCK_EX)` 拿到鎖後，行程 B 也來呼叫 `flock($lock, LOCK_EX)` 就會被作業系統暫停（阻塞）排隊。
- 等行程 A 呼叫 `flock($lock, LOCK_UN)`（或關閉檔案，甚至行程意外 crash 被殺掉時 OS 也會自動釋放），作業系統才會喚醒行程 B。

### 2. Shared Lock（共享鎖）vs Exclusive Lock（獨佔鎖）

- **`LOCK_SH`（共享鎖 / 讀鎖）**：允許多個行程**同時持有**，但期間不允許任何人拿到獨佔鎖。適合「多人同時讀取，且讀取期間不能有人寫入」的情境。
- **`LOCK_EX`（獨佔鎖 / 寫鎖）**：同一時間**只能由一個行程持有**，不論別人要拿共享鎖還是獨佔鎖都得等。適合「修改檔案」或「只讓一個人執行下載」。

| 目前已持有的鎖 \ 新來的請求 | 請求 `LOCK_SH`（共享） | 請求 `LOCK_EX`（獨佔）        |
| :-------------------------- | :--------------------- | :---------------------------- |
| **無鎖**                    | 立刻取得               | 立刻取得                      |
| **已被 `LOCK_SH` 鎖住**     | **立刻取得**（可並存） | 等待（等所有 `LOCK_SH` 釋放） |
| **已被 `LOCK_EX` 鎖住**     | 等待                   | 等待                          |

在「先寫暫存檔、再原子 `rename()`」的下載快取策略下，目標檔一旦出現就是完整且不可變的，讀取端（熱快取）不需要加鎖就能安全讀取，因此只需要在冷快取下載時使用 `LOCK_EX` 即可。

---

## 核心解法三要素

1. **獨立 `.lock` 檔 + 獨佔鎖（`LOCK_EX`）**：序列化同一個目標檔的下載操作，並**保留這個 0 bytes 的 `.lock` 檔不刪除**，讓所有行程永遠鎖在同一個 inode 上。
2. **雙重檢查鎖定（Double-Checked Locking）**：
    - **進鎖前先查一次**：熱快取直接回傳，零鎖開銷。
    - **拿鎖後再查一次**：前面排隊的人可能已經下載完了，命中就直接回傳。
3. **寫暫存檔 + 原子 `rename()`**：先下載到 `target.tmp.<隨機碼>`，確認完整後才一次 `rename()` 成正式檔名，避免其他請求看到下載到一半的壞檔。

### 執行時序

```mermaid
sequenceDiagram
    autonumber
    participant A as 請求 A（第 1 名）
    participant B as 請求 B（第 2 名）
    participant Lock as target.png.lock
    participant FS as 本地檔案系統

    A->>FS: 檢查目標檔是否存在：is_file(target)
    FS-->>A: 不存在（false）
    B->>FS: 檢查目標檔是否存在：is_file(target)
    FS-->>B: 不存在（false）

    A->>Lock: 請求獨佔鎖：flock(LOCK_EX)
    activate Lock
    Lock-->>A: 成功取得獨佔鎖
    B->>Lock: 請求獨佔鎖：flock(LOCK_EX)
    Note over B,Lock: 鎖已被請求 A 持有，阻塞排隊等待...

    A->>FS: 再次確認目標檔是否存在（雙重檢查）：is_file(target)
    FS-->>A: 仍不存在（false）
    A->>FS: 下載檔案至暫存檔 target.tmp.a1b2 並驗證完整
    A->>FS: 原子替換為正式檔名：rename(tmp, target)
    A->>Lock: 釋放獨佔鎖：flock(LOCK_UN)
    deactivate Lock
    Note over A: 下載完成，回傳目標檔 target

    activate Lock
    Lock-->>B: 鎖已釋放，喚醒並取得獨佔鎖
    Note over B: 清除 PHP 檔案狀態快取：clearstatcache()
    B->>FS: 再次確認目標檔是否存在（雙重檢查）：is_file(target)
    FS-->>B: 檔案已存在（true，快取命中！）
    B->>Lock: 釋放獨佔鎖：flock(LOCK_UN)
    deactivate Lock
    Note over B: 直接回傳目標檔 target（零重複下載）
```

---

## 簡單範例（PHP）

以「按需下載遠端檔案並快取到本地磁碟」為例（採用推薦的「保留 `.lock` 檔」做法）：

```php
<?php

declare(strict_types=1);

/**
 * 取得本地快取檔案路徑；若不存在則透過檔案鎖確保同一時間只有一個行程下載。
 */
function getOrDownloadFile(string $url, string $targetPath): string
{
    // ① 鎖前快速檢查（熱快取直接回傳，完全不碰鎖）
    if (is_file($targetPath)) {
        return $targetPath;
    }

    // 確保目錄存在（併發建立目錄時，mkdir 可能因別人搶先一步而回 false，需再確認 is_dir）
    $dir = dirname($targetPath);
    if (! is_dir($dir) && ! @mkdir($dir, 0o777, true) && ! is_dir($dir)) {
        throw new RuntimeException("無法建立目錄：{$dir}");
    }

    // ② 開啟獨立的鎖檔（用 'c' 模式：不存在就建立，存在也不會清空）
    $lockPath = $targetPath.'.lock';
    $lock = fopen($lockPath, 'c');
    if ($lock === false) {
        throw new RuntimeException("無法開啟鎖檔：{$lockPath}");
    }

    // ③ 取得獨佔鎖：若其他行程正在下載，這裡會暫停排隊直到對方釋放鎖
    if (! flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new RuntimeException("無法取得檔案鎖：{$lockPath}");
    }

    try {
        // ④ 雙重檢查：清除 PHP 的 stat 快取後，再確認一次目標檔是否已被前人下載完成
        clearstatcache(true, $targetPath);
        if (is_file($targetPath)) {
            return $targetPath;
        }

        // ⑤ 先下載到隨機暫存檔，避免污染正式檔名
        $tempPath = $targetPath.'.tmp.'.bin2hex(random_bytes(4));

        try {
            downloadToFile($url, $tempPath);

            // （選用）在此檢查檔案內容是否有效，例如驗證圖片或字型格式

            // ⑥ 原子性改名：正式對外可見
            if (! rename($tempPath, $targetPath)) {
                throw new RuntimeException("無法搬移暫存檔至：{$targetPath}");
            }
        } catch (Throwable $e) {
            // 任何步驟失敗都要把半殘的暫存檔清掉，讓下一個排隊的行程可以接手重試
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
            throw $e;
        }

        return $targetPath;
    } finally {
        // ⑦ 無論成功或拋例外，都一定解鎖並關閉檔案（刻意保留 0 bytes 的 .lock 檔不刪除）
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * 使用 cURL 將遠端檔案串流寫入本地檔案（避免整份讀進記憶體，並檢查 HTTP 狀態碼與 Content-Length）。
 */
function downloadToFile(string $url, string $destination): void
{
    $out = fopen($destination, 'wb');
    if ($out === false) {
        throw new RuntimeException("無法寫入暫存檔：{$destination}");
    }

    $ch = curl_init($url);
    if ($ch === false) {
        fclose($out);
        throw new RuntimeException('無法初始化 cURL');
    }

    curl_setopt_array($ch, [
        CURLOPT_FILE => $out,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_FAILONERROR => true, // HTTP 4xx / 5xx 直接視為失敗
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);

    try {
        $ok = curl_exec($ch);
        $error = curl_error($ch);
    } finally {
        fclose($out);
    }

    if ($ok === false) {
        throw new RuntimeException("下載失敗（{$url}）：{$error}");
    }
}
```

### 關鍵細節說明

- **為什麼不直接鎖 `$targetPath`？**
  冷快取時目標檔還不存在；如果為了加鎖先建立空的 `$targetPath`，其他行程在步驟 ① 看到 `is_file($targetPath)` 就會誤以為下載已完成而讀到空檔。
- **為什麼拿鎖後要呼叫 `clearstatcache(true, $targetPath)`？**
  PHP 會快取 `is_file()` / `stat()` 等檔案狀態結果；清掉快取才能保證讀到其他行程剛剛 `rename()` 完成的最新狀態。
- **為什麼開鎖檔用 `'c'` 而不是 `'w'`？**
  `'w'` 會在開檔瞬間把檔案截斷（truncate），在跨行程或跨平台上可能產生不必要的副作用；`'c'` 只在不存在時建立，不會更動既有內容，專為搭配 `flock()` 設計。
- **如果第 1 名下載失敗怎麼辦？**
  `catch` 會把半殘暫存檔刪掉，`finally` 會釋放鎖；排隊中的第 2 名醒來後檢查 `is_file($targetPath)` 仍為 `false`，就會自動接手重新下載，不會卡死。
- **為什麼保留 `.lock` 檔不刪除？**
  0 bytes 的 `.lock` 檔幾乎不佔磁碟空間，保留它能讓所有行程永遠鎖在同一個 inode 上，避免 `flock` + `unlink` 競態問題，實作最簡單也最穩健。若不希望 `.lock` 檔與快取檔混在同一個目錄，可以把鎖檔集中放在獨立目錄（例如 `storage/locks/<hash>.lock`）。

---

## 如果要清除 `.lock` 檔應該怎麼做？

多數情況直接保留空的 `.lock` 檔最省事；只有在目錄有整潔規範，或快取 key 數量極龐大（擔心長期累積大量 `.lock` 檔佔用 inode）時，才需要考慮清除鎖檔。

### 為什麼不能直接在 `finally` 呼叫 `unlink()`？

如果只是直接在 `finally` 裡加上 `unlink($lockPath)`，在 **3 個行程**同時進來時會出現經典的 **`flock` + `unlink` inode 競態問題**：

1. **行程 A** 開啟 `file.lock`（inode `#1`）並取得 `LOCK_EX`。
2. **行程 B** 也開啟 `file.lock`（inode `#1`），卡在 `flock()` 等待。
3. **行程 A** 完成後執行 `unlink('file.lock')`（檔名被移除，但 B 仍開著 inode `#1`），接著解鎖關檔。
4. **行程 B** 醒來，成功取得 **inode `#1`** 的鎖。
5. 此時 **行程 C** 呼叫 `fopen('file.lock', 'c')`。因為檔名已被 A 刪掉，OS 建立了一個**全新檔案（inode `#2`）**。
6. **行程 C** 對 **inode `#2`** 呼叫 `flock()` 立刻成功——**B 與 C 同時進入臨界區！**

### 做法一：獨立鎖檔目錄 + 排程定期清理（較簡單）

如果不想把 `getOrDownloadFile()` 寫得太複雜，可以把鎖檔集中到獨立目錄並交給背景排程清理：

1. **將 `.lock` 檔集中放在獨立目錄**（例如 `/tmp/download-locks/` 或 `storage/locks/<hash>.lock`），避免污染快取目標目錄。
2. **透過排程（cron）定期清理舊鎖檔**：挑選最後修改時間（`mtime`）超過一定時間（例如 1 天）且對應下載作業早已結束的 `.lock` 檔刪除；清理前可先嘗試非阻塞鎖 `flock($fp, LOCK_EX | LOCK_NB)` 確認當下無人持有鎖（僅在沒有其他行程會同時重試該冷快取 key 時最安全，例如目標快取檔已存在）。

### 做法二：請求結束時即時刪除（`fstat` / `stat` inode 驗證迴圈）

如果必須在每次請求結束時就立刻刪掉 `.lock` 檔，拿鎖後必須比對 `fstat($lock)` 與 `stat($lockPath)` 的 `dev` 和 `ino`：

- `fstat($lock)`：查**手上已上鎖的檔案指標**對應的裝置與 inode。
- `stat($lockPath)`：查**目前目錄路徑**指向的裝置與 inode。
- 兩者一致才代表鎖住的是「現在路徑上活著的那個檔」，否則解鎖並重開再搶；最後在**仍持有鎖的狀態下**先 `unlink()` 再解鎖。

```php
/**
 * @template T
 *
 * @param  callable(): T  $callback
 * @return T
 */
function withLock(string $lockPath, callable $callback): mixed
{
    while (true) {
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException("無法開啟鎖檔：{$lockPath}");
        }

        if (! flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new RuntimeException("無法取得檔案鎖：{$lockPath}");
        }

        $fdStat = fstat($lock);
        if ($fdStat === false) {
            flock($lock, LOCK_UN);
            fclose($lock);
            throw new RuntimeException("無法讀取鎖檔資訊：{$lockPath}");
        }

        clearstatcache(true, $lockPath);
        $pathStat = @stat($lockPath);

        // 確認手上鎖住的 inode 與目前路徑指向的是同一個檔案
        if ($pathStat !== false && $pathStat['ino'] === $fdStat['ino'] && $pathStat['dev'] === $fdStat['dev']) {
            break;
        }

        // 這個鎖檔已經被前人 unlink 掉了，放開重來
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    try {
        return $callback();
    } finally {
        // Windows 等不支援 POSIX inode 的環境 ino 會是 0，此時跳過 unlink
        if ($fdStat['ino'] !== 0) {
            @unlink($lockPath);
        }

        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
```

搭配使用時，只要把原本 `getOrDownloadFile()` 裡的手動開鎖／解鎖段改成呼叫 `withLock()` 即可：

```php
return withLock($targetPath.'.lock', function () use ($url, $targetPath): string {
    clearstatcache(true, $targetPath);
    if (is_file($targetPath)) {
        return $targetPath;
    }

    // 下載至暫存檔並原子 rename() ...
    return $targetPath;
});
```

---

## 避坑重點速查 Checklist

1. **不要直接對目標檔加鎖或邊下載邊寫入正式檔名**，避免其他請求看到半殘檔案。
2. **拿鎖後一定要 `clearstatcache(true, $targetPath)` 再 `is_file()`**，確實做到雙重檢查。
3. **暫存檔必須跟目標檔在同一個目錄／掛載點**，同一檔案系統內的 `rename()` 才是原子操作；跨磁碟會退化成複製加刪除。
4. **預設保留空的 `.lock` 檔即可，不要隨手在 `finally` 直接 `unlink($lockPath)`**：若確實需要清除鎖檔，請改用「獨立目錄 + 排程清理」或加上 `fstat()` / `stat()` 的 inode 驗證迴圈。
5. **跨多台主機時 `flock()` 不夠用**：`flock()` 僅保證單機本機檔案系統有效（NFS 等網路磁碟行為不可靠）；多機共用儲存應改用 Redis 分散式鎖，或直接在建置階段（如 Dockerfile）預先下載好檔案。
