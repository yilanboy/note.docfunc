---
date: '2026-12-04'
tags: [terraform]
---

# Provider Plugin Cache

用 Terraform 部署雲端資源時，需要先使用 `terraform init` 下載該雲端對應的 Provider。
這個 Provider 會被下載到當前資料夾的 `.terraform` 目錄下。Provider 檔案其實相當的大，
如果你的 Terraform 專案較多，你會發現你的電腦硬碟空間可能被吃的所剩無幾。

Terraform 官方其實提供一個方法讓不同的專案可以共享一個 Provider，也就是 Provider Plugin Cache。將 Provider 下載到一個共用的資料夾後，不同的專案可以共用這個 Provider，避免重複下載。

## 開啟 Provider Plugin Cache 設定

要開啟 Provider Plugin Cache，有兩個方式，其一是在 Home 目錄下建立一個 `.terraformrc` 檔案，並寫上：

```hcl
plugin_cache_dir = "$HOME/.terraform.d/plugin-cache"
```

其二是設定環境變數：

```bash
export TF_PLUGIN_CACHE_DIR="$HOME/.terraform.d/plugin-cache"
```

開啟 Provider Plugin Cache 後，之後你每次執行 `terraform init` 時，Provider 就會被下載到 `~/.terraform.d/plugin-cache` 目錄下。

```text
➜ tree .
.
└── registry.terraform.io
    └── hashicorp
        ├── archive
        │  └── 2.8.1
        │      └── darwin_arm64
        │          ├── LICENSE.txt
        │          └── terraform-provider-archive_v2.8.1_x5
        └── aws
           ├── 6.64.0
           │   └── darwin_arm64
           │      ├── LICENSE.txt
           │      └── terraform-provider-aws_v6.64.0_x5
           └── 6.75.0
               └── darwin_arm64
                   ├── LICENSE.txt
                   └── terraform-provider-aws_v6.75.0_x5
```

然後透過軟連結的方式，將 Provider 連結到專案的 `.terraform/plugins` 目錄下，這樣就可以避免重複下載。

```text
darwin_arm64 -> /Users/allen/.terraform.d/plugin-cache/registry.terraform.io/hashicorp/aws/6.75.0/darwin_arm64
```

## 注意事項

- 開啟 Provider Plugin Cache 後，注意之後不能同一時間執行多個 `terraform init`。
- Plugin Cache 中的舊版本 Provider 不會自動清理，需要我們定時手動清理。

## 參考資料

- [Provider Plugin Cache](https://developer.hashicorp.com/terraform/cli/config/config-file#provider-plugin-cache)
