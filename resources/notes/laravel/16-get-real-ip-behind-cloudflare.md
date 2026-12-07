---
date: '2026-12-07'
tags: [laravel, cloudflare, security, proxy, pest]
---

# 在 Cloudflare 代理後方取得用戶真實 IP（Laravel 設定與測試）

當 Laravel 應用程式部署在 Cloudflare 反向代理後方（**用戶 → Cloudflare → Server**），TCP 連線實際上是 Cloudflare 邊緣節點建立的，因此 Server 收到的 `REMOTE_ADDR` 會是 Cloudflare 的 IP。

如果沒有正確設定 Trusted Proxies，全站的 `request()->ip()`、Rate Limit（登入節流、留言節流、API `throttle`）與日誌紀錄都會把所有訪客當成同一批代理 IP。這篇筆記整理背後的網路原理、常見地雷，以及在 Laravel 中的正確設定與測試方式。

---

## 一、為什麼連線層的真實 IP 無法偽造？

許多人會疑惑：「IP 封包裡的 Source IP 不是可以修改嗎？」

確實，在純無狀態協定（例如 UDP）或未建立完整連線的場景下，底層 IP 封包的 Source IP 理論上可以亂填（稱為 IP Spoofing，常用於 UDP 反射攻擊或 SYN Flood）。

但 **HTTP/HTTPS 建立在必須雙向交握的協定（TCP 三向交握 + TLS，或 HTTP/3 的 QUIC + TLS）之上**：

1. 攻擊者送出 `SYN` 封包給 Cloudflare，若把封包上的 Source IP 偽造成無辜第三方的 IP。
2. Cloudflare 會把 `SYN-ACK` 回傳給封包上寫的那個假 IP。
3. 攻擊者收不到 `SYN-ACK`，無法回傳 `ACK` 完成交握，連線根本建不起來，自然也送不出任何 HTTP 請求。

因此，只要一個 HTTP/HTTPS 請求成功抵達代理或伺服器，**當下建立連線的那一端 IP（`REMOTE_ADDR`）就是真實且不可偽造的**。

> **備註**：透過 VPN、代理池（Proxy）或 Botnet 連線並不屬於「偽造 IP」，而是真的換了一台機器完成合法交握。因此針對高風險操作（例如留言、註冊），實務上仍應搭配 Cloudflare Turnstile 等驗證機制。

---

## 二、為什麼 `X-Forwarded-For` 可以被偽造？以及它的 Append 機制

### 1. Header 本身只是純文字

與連線層的 `REMOTE_ADDR` 不同，`X-Forwarded-For` 只是 HTTP Request Header 裡的純文字。任何用戶都能直接用 `curl` 塞入任意值：

```bash
curl -H "X-Forwarded-For: 198.51.100.99" https://example.com
```

### 2. Append（附加）機制

反向代理（如 Cloudflare）在轉發請求時，預設行為是**把「自己看到的上一跳連線來源 IP」附加（append）到 `X-Forwarded-For` 的最右邊**，並保留原本左側已存在的內容——**不是覆寫，也不是填代理自己的 IP**。

假設真實 IP 為 `203.0.113.50` 的攻擊者故意帶上假標頭 `X-Forwarded-For: 198.51.100.99`：

1. **用戶（`203.0.113.50`）→ Cloudflare（`172.68.10.20`）**
   Cloudflare 看到實際 TCP 連線來源 IP 是 `203.0.113.50`，附加在尾端：
   `X-Forwarded-For: 198.51.100.99, 203.0.113.50`
2. **Cloudflare（`172.68.10.20`）→ Server（Laravel）**
   Server 與 Cloudflare 建立 TCP 連線，因此 `REMOTE_ADDR` 為 `172.68.10.20`，同時收到 Cloudflare 轉發的 `X-Forwarded-For: 198.51.100.99, 203.0.113.50`。

可以看到：**越靠右邊的 IP 越接近伺服器（由代理寫入，可信度高）；越靠左邊的內容越容易是用戶端自行塞入的假資料**。

---

## 三、請求經過 Proxy 到 Server 的解析流程

以下透過兩張圖完整呈現「Proxy 附加來源 IP」與「Laravel Server 從右至左找出真實 IP」的過程：

```mermaid
sequenceDiagram
    participant C as "Client (203.0.113.50)"
    participant CF as "Cloudflare Proxy (172.68.10.20)"
    participant S as "Laravel Server"

    C->>CF: "HTTP 請求 + 偽造 Header: X-Forwarded-For: 198.51.100.99"
    Note over CF: "看到 TCP 連線來源 203.0.113.50，append 至最右側"
    CF->>S: "REMOTE_ADDR=172.68.10.20, X-Forwarded-For: 198.51.100.99, 203.0.113.50"
    Note over S: "1. 確認 REMOTE_ADDR (172.68.10.20) 屬於受信任的 Cloudflare IP"
    Note over S: "2. 從右至左掃描 X-Forwarded-For，略過受信任的 Proxy IP"
    Note over S: "3. 遇到第一個非 Proxy IP (203.0.113.50) 即停止，忽略左側偽造值"
```

Server 端（Symfony `Request::getClientIps()`）的判斷分支如下：

```mermaid
flowchart TD
    A["收到請求: 取得 REMOTE_ADDR 與 X-Forwarded-For"] --> B{"REMOTE_ADDR 是否在 Trusted Proxies 清單內?"}
    B -- "否 (直接連線或未授權來源)" --> C["忽略 X-Forwarded-For，直接回傳 REMOTE_ADDR"]
    B -- "是 (來自受信任的 Cloudflare IP)" --> D["從最右邊開始往左掃描 X-Forwarded-For"]
    D --> E{"當前 IP 是否仍在 Trusted Proxies 清單內?"}
    E -- "是 (多層受信任代理的 IP)" --> F["略過此 IP，繼續往左一個"]
    F --> E
    E -- "否 (遇到第一個非 Proxy IP)" --> G["停止掃描，回傳該 IP (203.0.113.50) 作為用戶真實 IP"]
```

---

## 四、為什麼不建議使用 `trustProxies(at: '*')`？

很多教學會圖方便叫你直接在 `bootstrap/app.php` 寫：

```php
// 危險示範：不要在面向公網的服務這樣寫
$middleware->trustProxies(at: '*');
```

在 Laravel / Symfony 底層，`at: '*'` 會被展開為信任所有 IPv4 與 IPv6（`['0.0.0.0/0', '::/0']`）。對照上面「從右至左掃描」的邏輯，就會立刻看出問題：

1. Server 先判定 `REMOTE_ADDR`（`172.68.10.20`）在 `0.0.0.0/0` 內（受信任）。
2. 從右至左掃描 `X-Forwarded-For` 中的 `198.51.100.99, 203.0.113.50`：
   - `203.0.113.50` 符合 `0.0.0.0/0` → **錯誤略過！**
   - `198.51.100.99` 也符合 `0.0.0.0/0` → 整條清單都被視為受信任代理，Symfony 退回最左邊的 `198.51.100.99` → **直接採信攻擊者偽造的假 IP！**

**後果**：攻擊者只要每次發請求時隨機換一個 `X-Forwarded-For: 10.0.x.y`，就能輕鬆繞過所有基於 IP 的 Rate Limit（登入暴力破解、留言洗版、API 限流）。

---

## 五、在 Laravel 中正確設定 Cloudflare Trusted Proxies

在 `bootstrap/app.php` 的 `withMiddleware()` 中，將 `trustProxies(at: [...])` 明確指定為 [Cloudflare 官方公布的 IPv4 與 IPv6 網段](https://www.cloudflare.com/ips/)：

```php
<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    // ...
    ->withMiddleware(function (Middleware $middleware) {
        // Cloudflare 官方 IP 網段 (https://www.cloudflare.com/ips-v4, /ips-v6)
        // 刻意排除 X-Forwarded-Host 與 X-Forwarded-Prefix，避免 Host Header 注入風險
        $middleware->trustProxies(
            at: [
                // IPv4
                '173.245.48.0/20',
                '103.21.244.0/22',
                '103.22.200.0/22',
                '103.31.4.0/22',
                '141.101.64.0/18',
                '108.162.192.0/18',
                '190.93.240.0/20',
                '188.114.96.0/20',
                '197.234.240.0/22',
                '198.41.128.0/17',
                '162.158.0.0/15',
                '104.16.0.0/13',
                '104.24.0.0/14',
                '172.64.0.0/13',
                '131.0.72.0/22',
                // IPv6
                '2400:cb00::/32',
                '2606:4700::/32',
                '2803:f800::/32',
                '2405:b500::/32',
                '2405:8100::/32',
                '2a06:98c0::/29',
                '2c0f:f248::/32',
            ],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->create();
```

### 為什麼 `headers` 要刻意排除 `X-Forwarded-Host`？

- 我們只需要 `FOR`（真實 IP）、`PORT`（埠號）與 `PROTO`（判斷是否為 HTTPS，讓 `route()` / `url()` 產生 `https://`）。
- Cloudflare 會保留原本的 `Host` 標頭，不需要 `X-Forwarded-Host`。如果沒有排除，攻擊者（或代理未剝除時）送出 `X-Forwarded-Host: evil.example.com` 可能污染應用程式產生的重設密碼連結或重新導向網址。

> **提示**：Cloudflare 的 IP 網段很少變動，但仍建議每隔一段時間對照 `https://www.cloudflare.com/ips-v4` 與 `https://www.cloudflare.com/ips-v6` 確認一次；若不想手動維護靜態清單，也可以搭配快取排程動態更新設定。

---

## 六、如何撰寫 Pest Feature Test 驗證設定？

要確認 `TrustProxies` middleware 真的照預期運作，不能只用 `Request::create()` 單獨測，因為 middleware 是在 HTTP Kernel 流程中執行的。我們可以用兩個測試技巧完成端到端驗證：

1. **在測試 `beforeEach()` 動態註冊臨時路由**：
   利用每個測試都在記憶體中建立獨立 `Application` 實例的特性，用 `Route::get('/_test/proxy-ip', ...)->middleware('web')` 直接塞入測試路由。測試結束後會隨著記憶體釋放自動消失，完全不會污染專案的 `routes/` 目錄。
2. **用 `withServerVariables(['REMOTE_ADDR' => ...])` 模擬連線來源**：
   - `withHeaders([...])` 用來模擬 **HTTP 請求標頭**（如 `X-Forwarded-For`、`X-Forwarded-Proto`）。
   - `withServerVariables([...])` 用來覆寫 **Web Server 填入的 `$_SERVER` 參數**（如 `REMOTE_ADDR`），這是 `withHeaders()` 無法設定的。

完整測試檔 `tests/Feature/TrustedProxyTest.php` 如下：

```php
<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_test/proxy-ip', fn (Request $request) => [
        'ip'     => $request->ip(),
        'host'   => $request->getHost(),
        'secure' => $request->isSecure(),
    ])->middleware('web');
});

test('resolves real IPv4 client IP through Cloudflare while ignoring spoofed leftmost X-Forwarded-For', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.20'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.99, 203.0.113.50'])
        ->get('/_test/proxy-ip')
        ->assertOk()
        ->assertJson(['ip' => '203.0.113.50']);
});

test('resolves real IPv6 client IP through Cloudflare', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '2606:4700::1'])
        ->withHeaders(['X-Forwarded-For' => '2001:db8::42'])
        ->get('/_test/proxy-ip')
        ->assertOk()
        ->assertJson(['ip' => '2001:db8::42']);
});

test('ignores X-Forwarded-For from non-Cloudflare IPs', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.50'])
        ->get('/_test/proxy-ip')
        ->assertOk()
        ->assertJson(['ip' => '198.51.100.99']);
});

test('honors X-Forwarded-Proto from Cloudflare while ignoring X-Forwarded-Host', function () {
    $response = $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.20'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host'  => 'evil.example.com',
        ])
        ->get('/_test/proxy-ip')
        ->assertOk()
        ->assertJson(['secure' => true]);

    expect($response->json('host'))->not->toBe('evil.example.com');
});
```

這四個測試各自驗證了一條安全邊界：

1. **Cloudflare IPv4 + 偽造左側 IP**：驗證從右至左掃描會停在 `203.0.113.50`，只要哪天誤設成 `at: '*'`，這個測試就會立刻抓出漏洞。
2. **Cloudflare IPv6**：確保 IPv6 CIDR 清單有效。
3. **非 Cloudflare 來源嘗試偽造**：即使有人繞過 Cloudflare 直連後端並塞入假標頭，仍會被忽略並回傳實際的 `REMOTE_ADDR`。
4. **HTTPS 辨識與防 Host 注入**：確保 `X-Forwarded-Proto` 正常生效，且 `X-Forwarded-Host` 不會被採信。
