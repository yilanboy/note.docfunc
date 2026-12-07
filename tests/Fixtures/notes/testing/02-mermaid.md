---
date: '2026-09-03'
updated: '2026-09-04'
tags: [testing]
---

# Mermaid Diagram Testing

This note tests mermaid diagram rendering and zooming.

```mermaid
graph TD;
    A[開始流程] --> B[處理資料];
    B --> C[測試圖表流程];
```

## Tall Sequence Diagram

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
    A->>FS: 建立暫存檔並開始串流下載
    A->>FS: 下載檔案至暫存檔 target.tmp.a1b2
    A->>FS: 驗證下載檔案大小與內容完整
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
