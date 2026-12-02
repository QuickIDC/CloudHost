# QuickIDC 魔方 V10 服务器模块

把快简云（QuickIDC）CloudHost 接到智简魔方业务管理系统 V10（ZJMF-CBAP v10）的服务器模块。

## 目录

```text
plugins/zjmfv10/quickidc/
├── quickidc.php          # 模块入口（MetaData / ConfigOptions / 生命周期）
├── README.md
└── templates/
    ├── common.css        # 客户端样式
    ├── common.js         # 客户端请求封装
    ├── info.html         # 实例信息
    ├── nat.html          # NAT 端口转发
    ├── ipv4.html         # 公网 IPv4
    ├── ipv6.html         # 公网 IPv6
    └── proxy.html        # 反向代理
```

## 安装

仓库里的 `zjmfv10` 只是财务系统分类目录；安装时复制内层的 `quickidc` 目录到魔方 V10 的：

```text
/public/plugins/server/idcsmart_common/module/quickidc/
```

确保 Web 用户可读，然后在后台：

1. `商品管理 → 接口管理 → 子接口管理 → 新建接口`
2. 服务器模块选择 `快简云 QuickIDC（魔方V10）`
3. 填写：
   - **IP 地址**：QuickIDC 主控地址
   - **端口**：主控端口，例如 `1881`
   - **哈希（hash）**：QuickIDC Bearer Token（系统设置 → 令牌）
   - **SSL**：主控为 HTTPS 时勾选
4. 新建主接口，模块类型选「通用产品」，地址和 hash 与上一步一致
5. 商品 → 接口管理 → 基础配置，选择刚创建的接口
6. 商品 → 接口管理 → 配置选项，按需设置下面的配置项

## 配置项

| key | 说明 | 默认 |
|---|---|---|
| `host_name` | QuickIDC 主机标识 `hs_name`，必填 | — |
| `image` | 默认镜像名，需与主控一致 | `debian12` |
| `cpus` | CPU 核数 | `1` |
| `memory` | 内存 MB | `1024` |
| `disk` | 硬盘 MB | `8192` |
| `gpu_mem` | GPU 显存 MB，0 不分配 | `0` |
| `ingress` | 入站/下行带宽 Mbps | `100` |
| `egress` | 出站/上行带宽 Mbps | `100` |
| `traffic_limit` | 月流量 MB，0 不限 | `102400` |
| `nat_limit` | NAT 转发数量 | `10` |
| `proxy_limit` | 反向代理数量 | `10` |
| `ipv4_limit` | 独立公网 IPv4 数量 | `1` |
| `ipv6_limit` | 独立公网 IPv6 数量 | `1` |
| `bak_num` | 最大备份数 | `1` |
| `iso_num` | 最大光盘数 | `1` |
| `pci_ids` | PCIe 直通 ID，逗号分隔 | — |
| `usb_ids` | USB 直通 ID，逗号分隔 | — |
| `dat_num` | 最大数据盘数 | `1` |
| `dat_all` | 数据盘总容量 MB | `0` |
| `flu_rst` | 旧版流量重置规则 `天数,限速,时间戳` | `31,10,0` |
| `plan_name` | 可选：主控套餐名 | — |

> `plan_name` 非空时，主控会以套餐规格和配额为准；否则受 Go 版创建接口支持的字段限制，`nat_num/web_num/bak_num/iso_num/pci/usb/dat` 等配额字段不会生效（客户端页面仍按插件配置限制 NAT/代理/IP 数量）。

## 客户端页面

实例开通后，客户在服务详情可以看到：

- **实例信息**：状态、系统、CPU/内存/硬盘、带宽、流量、IP、系统账号密码、控制台、QuickIDC 管理入口
- **NAT 转发**：创建/删除端口映射，支持一次创建连续端口
- **公网 IPv4**：通过主控 `public_ips` 分配 1:1 NAT 公网地址
- **公网 IPv6**：通过 `nic_type=pub` 网卡从 IPv6 地址池分配
- **反向代理**：添加/编辑/删除域名反代

页面是否显示由 `nat_limit` / `ipv4_limit` / `ipv6_limit` / `proxy_limit` 是否大于 0 决定。

## 已对齐的 Go 接口

- `GET /api/system/stats`：连接测试
- `POST /api/client/create/:hs_name`：开通（异步任务 + 409 幂等）
- `GET /api/client/detail/:hs_name/:vm_uuid`：详情
- `GET /api/client/status/:hs_name/:vm_uuid`：状态
- `GET /api/client/remote/:hs_name/:vm_uuid`：控制台 `console_url`
- `GET /api/client/temptoken/:hs_name/:vm_uuid`：临时登录票据
- `POST /api/client/powers/:hs_name/:vm_uuid`：开机/关机/重启/硬关机/硬重启
- `PUT /api/client/update/:hs_name/:vm_uuid`：升降级
- `POST /api/client/reinstall/:hs_name/:vm_uuid`：重装
- `POST /api/client/password/:hs_name/:vm_uuid`：改密
- `DELETE /api/client/delete/:hs_name/:vm_uuid`：删除（自动处理 `confirm_owner`）
- `GET/POST/DELETE /api/client/natget|natadd|natdel/...`：NAT
- `GET/POST/DELETE /api/hosts/:hs_name/vms/:vm_uuid/public_ips...`：公网 IPv4
- `GET/POST/DELETE /api/client/ipaddr/...`：IPv6 网卡
- `GET/POST/PUT/DELETE /api/client/proxys/...`：反向代理

Go 版对所有非 GET 请求启用 CSRF 校验，模块会自动获取 `/api/csrf-token` 并携带 `X-CSRF-Token`，遇到 403 会刷新后重试一次。

## 说明与限制

- 实例标识使用 `zj-{hostid}`，并写入 `idcsmart_module_idcsmart_common_server_host_link.vserverid`；不要手工修改该字段。
- 系统密码保存在主机链接表中（`password_encrypt`），面板会解密后传给模块。
- 重装系统时 V10 会把所选操作系统的参数传给 `reinstall_os`。请确保该参数是主控镜像名（如 `debian12`、`ubuntu22.04`）；如果使用 `显示名^镜像名` 格式，模块会自动取 `^` 后的镜像名。
- Go 版 `handleVMCreate` 非套餐模式只读取 CPU/内存/磁盘/GPU/带宽/流量等字段；配额类字段需要 `plan_name`。
- 流量信息取主控最近一次 Agent 上报；Go 版没有 `flu_used`，面板不提供“立即归零”的流量重置按钮。
- Go 版 `NCConfig` 没有 `nic_tips` 字段，IPv6 页面的备注不会持久化，页面会显示自动描述。
- 快照、备份、ISO、USB 直通等接口暂未在 V10 客户端页面中暴露，但后端已支持，后续可按需扩展。
- 模块文件使用 PHP 7.2+ 语法，兼容魔方 V10 的 PHP 7.2–7.4 环境。
