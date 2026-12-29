# Xboard 精简版

> 基于 [cedar2025/Xboard](https://github.com/cedar2025/Xboard) 的**个人自用**版本。
> 只保留 XrayR 对接与节点 / 用户管理，删掉了全部商业与运营模块。

<div align="center">

![PHP](https://img.shields.io/badge/PHP-8.2+-green.svg)
![Laravel](https://img.shields.io/badge/Laravel-12-red.svg)
![License](https://img.shields.io/badge/License-MIT-yellow.svg)

</div>

---

## 目录

- [为什么精简](#为什么精简)
- [部署](#部署)
- [装完之后](#装完之后)
- [内部机制](#内部机制)
- [运行时](#运行时)
- [目录结构](#目录结构)
- [踩坑](#踩坑)
- [回滚](#回滚)

## 为什么精简

上游 Xboard 是一套完整的机场系统：套餐、订单、支付、优惠券、工单、返佣、多主题、插件市场。
自用场景下一个都用不上，反而带来三个负担：

1. **攻击面** —— 支付回调、优惠券核销这些接口全都要跟着修漏洞
2. **部署成本** —— 依赖多、镜像大、首次配置要填一堆运营参数
3. **认知成本** —— 只想加个节点，得先搞懂套餐和订单的关系

这里只留「一个人管几台机器几个用户」真正需要的部分。

### 规模对比

| 指标 | 原版 | 本版 |
|---|---|---|
| `app/` 代码行数 | 31,098 | **17,374**（−44%） |
| PHP 文件数 | 400+ | **133** |
| 节点协议 | 11 种 | **3 种** |
| XrayR 接口 | 6 个 | **5 个** |
| 控制器 | 40+ | **22** |

### 保留

| 模块 | 说明 |
|---|---|
| **XrayR 对接** | `config` / `user`（ETag / 304）、`push` 流量、`alive` 在线设备、`status` 负载与同步状态；节点禁用即停服 |
| 节点管理 | vmess / vless（REALITY、flow、encryption）/ shadowsocks（含 2022 系列） |
| 权限组 | 控制哪些用户能用哪些节点 |
| 路由管理 | 节点级分流规则 |
| 用户管理 | 流量 / 到期 / 限速 / 设备数 / 封禁 / 重置订阅 |
| 订阅下发 | `/s/{token}`，按 UA 适配 **11 种**客户端格式 |
| 后台面板 | React dist（菜单已裁剪，见[后台](#后台菜单)） |
| 定时任务 | 流量重置 / 日志清理 / 在线状态清理 |

### 移除

| 类别 | 内容 |
|---|---|
| 交易 | 订单 · 支付 · 优惠券 · 礼品卡 · 邀请返佣 |
| 运营 | 工单 · 知识库 · 公告 |
| 通知 | 邮件（含邮箱验证、邮件链接登录）· Telegram 机器人 |
| 统计 | 收入统计 · 用户流量日志 · 节点负载历史 |
| 运维 | 在线更新 · 数据库备份 · 多主题切换 |
| 基础设施 | WebSocket 节点通道 · 机器节点集群 · 流量审计队列（节点负载与在线状态改由 UniProxy `status` / `alive` 上报，只存缓存不落库） |
| 协议 | trojan · hysteria · tuic · anytls · socks · naive · http · mieru |
| 依赖 | stripe · google-cloud-storage · workerman · spatie-db-dumper · ip2region · linfo 等 |

> 逐批次的精简过程见 [`docs/slimming-report.md`](docs/slimming-report.md)。

---

## 部署

全程在**服务器**上完成，不需要本地克隆。容器镜像由 GitHub Actions 预构建
（`ghcr.io/activity163/xboard:latest`，amd64 / arm64），服务器不现场编译。

### 1. 拉代码

```bash
apt update && apt install -y git
git clone https://github.com/Activity163/Xboard.git
cd Xboard
```

### 2. 安装

```bash
touch .env
docker compose -f compose.image.yaml run --rm \
  -e ENABLE_SQLITE=true \
  -e ENABLE_REDIS=true \
  -e ADMIN_ACCOUNT=admin@example.com \
  xboard php artisan xboard:install
```

安装程序会依次完成：生成 `APP_KEY` → 建表 → 初始化 `server_token` →
创建默认订阅 → 创建管理员（并分配该订阅）→ 装默认插件。

**输出里有两样东西只打印一次，当场记下来**：管理员密码、后台路径。

> ⚠️ **不要加 `-it`**。远程 SSH 没有 TTY，会报
> `cannot attach stdin to a TTY-enabled container`。

> ⚠️ **`.env` 必须存在且为空**。安装程序要往这个文件写配置，Docker 方式下不能删掉它。

### 3. 启动

```bash
docker compose -f compose.image.yaml up -d
docker compose -f compose.image.yaml logs -f xboard
```

看到自动调优、迁移结果以及 `[supervisor]` 启动行说明起来了（PID 每次不同）：

```
[entrypoint] Auto-tune (profile=minimal): cpus=2 mem=512MiB slots=3 -> octane=1 queue_mode=inline ...
[entrypoint] Applying database migrations
[supervisor] redis=17 web=22 queue=off horizon=off caddy=off
```

> 新镜像默认 `AUTO_MIGRATE=true`：只有以默认 supervisor 命令启动且 `.env` 已标记 `INSTALLED=true/1` 时，
> entrypoint 才会在启动 worker 前执行 `php artisan migrate --force --no-interaction`（最多重试 3 次）。
> `docker compose run ... php artisan xboard:install` 等显式命令不会触发迁移。

### 4. 配置对外地址

```bash
sed -i 's#^APP_URL=.*#APP_URL=https://你的域名#' .env
docker compose -f compose.image.yaml restart xboard
```

`APP_URL` 会影响订阅链接、回调地址，必须是对外可访问的地址。

### 反向代理

仓库自带的 `compose.image.yaml` 用的是**外挂 Caddy** 方案，适合宿主机上已经有
Caddy / Nginx 的情况：

```
浏览器 → 宿主机 Caddy → xboard:7001
```

它的关键配置是 `ENABLE_CADDY=false` + 接入外部 Docker 网络：

```yaml
networks:
  - nezha-dashboard_default   # 改成你自己的 external 网络名
environment:
  - ENABLE_CADDY=false        # Octane 直接绑 0.0.0.0:7001
```

外挂 Caddy 侧：

```caddyfile
你的域名 {
	encode zstd gzip
	reverse_proxy xboard:7001 {
		header_up Host {host}
		header_up X-Forwarded-Proto {scheme}
	}
}
```

> 两个容器必须在同一 Docker 网络里，Caddy 才能用容器名 `xboard` 解析。
> `external: true` 表示复用既有网络而不是新建。

**想用镜像内置 Caddy**（单机最简单）：删掉 `networks` 整段，`ENABLE_CADDY` 改 `true`。
此时 Caddy 占 7001，Octane 自动退到 `127.0.0.1:7002`，宿主机只需把域名指过来。

**想直接 IP:端口访问**：删掉 `networks` 段，保持 `ENABLE_CADDY=false`，
然后访问 `http://服务器IP:7001`。

---

## 装完之后

> 下面几段查询命令按 **SQLite 部署**写（`/www/.docker/.data/database.sqlite`）。
> 用 MySQL / PostgreSQL 的话，把 `docker exec ... php -r` 换成对应客户端即可，SQL 本身通用。

### 找回后台路径

后台路径**不落盘**，只在那一次安装输出里出现。它等于 `crc32b(APP_KEY)`，随时可重算：

```bash
docker exec xboard php /www/artisan tinker --execute='echo hash("crc32b", config("app.key"));'
```

> 别用 `php -r`，那个入口不加载 Laravel，`config()` 会报 undefined function。

访问 `https://你的域名/<这串哈希>`。

### 加节点

后台 **节点管理 → 节点管理 → 添加节点**。

新建节点时如果没勾权限组，会自动加入**全部现有权限组** —— 否则节点建完对任何用户
都不可见，XrayR 拉不到用户。编辑时手动清空则尊重你的选择。

### 导入外部节点（分享链接）

如果你已经有一个部署在别处、**不打算接入本面板 XrayR** 的节点（例如自建外部 VLESS / VMess / SS 节点、CF 优选链接），只想让它跟随你的订阅一起下发：

- **后台界面**：**节点管理 → 节点管理** 列表右上角点 **「导入链接」**，把一条或多条 `vless://` / `vmess://` / `ss://` 链接粘贴进文本框（每行一条）确认即可。默认加入全部权限组。导入后在后台节点列表里会显示蓝色圆点，鼠标悬停提示 **「外部节点」**。
- **命令行**：`docker exec xboard php artisan server:import "vless://..." --name-prefix="外部-"`（多条链接作为多个参数传入；可用 `--group-ids=1,2` 指定权限组）。
- **API**：`POST /api/v2/<secure_path>/server/manage/importLinks`，JSON `{"links": "链接文本或多行", "group_ids": ["1"]}`，返回 `{created, nodes, failed}`，部分链接解析失败不影响其余节点入库并返回逐条原因。

与本地托管节点（`node_source = local`，默认）的区别：
- 使用链接自带的**固定 UUID / 密码**下发给所有订阅者，不按面板用户 UUID 派生；名称中的 `#备注` 会 URL 解码作为节点名。
- 只进订阅、**不交给本地面板 XrayR 托管**：`/UniProxy` 等后端接口对外部节点返回 `404 + X-Node-State: absent`，防止外部节点 ID 被误配到 XrayR 后当作本地入站启动。
- 不套用 XrayR 的功能裁剪（例如外部节点的 ECH / multiplex 不会被强制关闭）；`tls_settings.ech` 额外支持 `doh_url`（解析 `ech=<域名>+<DoH>` 动态格式），并在通用 VLESS 链接（v2rayN/v2rayNG）和 Shadowrocket 中保留 `ech` 参数；mihomo（≥ 1.19.9）和 sing-box（≥ 1.5.0）下发原生 ECH 配置，低于最低版本的 mihomo/sing-box 客户端会自动隐藏不兼容的 ECH 节点。
- **流量不经过本面板**，所以外部节点的用量不会计入面板套餐流量；所有订阅到它的用户共用同一个外部凭据。后台可用原有编辑界面修改名称、权限组、排序、显示/启停，固定凭据和 ECH DoH 参数会保留。

### 分配订阅

后台 **用户管理 → 编辑用户 → 订阅**，下拉选「章鱼哥专属」并保存。

安装时已经把这个订阅分配给管理员了，正常情况**不用再动**。
原理见[内部机制 · 订阅只是模板](#订阅plan只是模板)。

### 对接 XrayR

节点服务器上部署 [XrayR](https://github.com/XrayR-project/XrayR)，配置：

```yaml
PanelType: "Xboard"
ApiConfig:
  ApiHost: "https://你的域名"
  ApiKey: "后台【系统配置】里的通讯密钥（server_token）"
  NodeID: 1
  NodeType: vmess        # vmess / vless / shadowsocks
```

`ApiKey` 就是安装时自动生成的那个 `server_token`。忘了可以查：

```bash
docker exec xboard php -r '
$d = new PDO("sqlite:/www/.docker/.data/database.sqlite");
foreach ($d->query("select value from v2_settings where name=\"server_token\"") as $r) echo $r["value"], "\n";'
```

面板侧实现五个接口（`app/Http/Controllers/V1/Server/UniProxyController.php`）：

| 接口 | 作用 |
|---|---|
| `GET /api/v1/server/UniProxy/config` | 下发节点配置（传输、TLS / REALITY、阻断路由等） |
| `GET /api/v1/server/UniProxy/user` | 下发该节点的可用用户列表 |
| `POST /api/v1/server/UniProxy/push` | 接收流量上报，入队后落到 `v2_user.u` / `.d` |
| `POST /api/v1/server/UniProxy/alive` | 接收在线用户 `{"uid": ["ip", ...]}`：节点列表「在线人数」、用户「在线设备数 / 最后在线时间」 |
| `POST /api/v1/server/UniProxy/status` | 接收负载与同步状态：节点状态悬浮框里的 CPU / 内存 / 磁盘 / 运行指标 |

> **节点鉴权**：每个请求携带通讯密钥。面板优先读请求头 `X-Node-Token`，并继续接受 `token` 查询参数（旧版 XrayR）。
> 密钥放进 URL 会进入访问日志、反向代理与 CDN 记录；升级面板后把节点的 `ApiConfig.TokenInHeader` 打开即可彻底移出 URL。
> 校验使用 `hash_equals` 常量时间比较，未初始化 `server_token` 时一律拒绝。

前两个支持 `ETag` / `304`，XrayR 轮询时不会重复传输。后两个每个上报周期一次，数据只放缓存，节点停报 5 分钟后过期。

节点状态圆点：红 = 未运行（5 分钟没拉过配置）；黄 = 无人使用或异常（没有流量上报，**或节点拒绝了最新配置**）；绿 = 正常。
内核健康判定要求 `status.sync` 存在、`sync.error` 为空且显式 `sync.ok` 不为 false；缺字段不会被误报为健康。
资源 `used` 会限制在 `[0, total]`。节点拒绝配置时仍用上一份有效配置运行，悬浮框里「内核状态」显示 OFF，具体原因见面板日志
（`Node rejected its configuration`）或接口 `/server/manage/getNodes` 返回的 `metrics.sync_error`。

节点在后台被关闭（`enabled = false`）后，`config` / `user` 返回 `410` + 响应头 `X-Node-State: disabled`，
XrayR 据此立即停止服务；`push` 仍可用，用于回收下线前的流量。面板前的 CDN / 反代需透传这个响应头。

节点在后台被**删除**、而节点端仍指向它的 ID 时，`config` / `user` 返回 `404` + 响应头 `X-Node-State: absent`。
XrayR 按与「关闭」相同的方式处理：停止服务、删除本地快照、继续轮询；面板重新创建同 ID 的节点后自动恢复。
这样不会留下「面板里没有、节点还在服务」的幽灵节点。反代/路由造成的**裸 404**（无该响应头）仍按「面板暂不可用」
处理并保留快照，不会误下线——旧版 XrayR 也只把它当普通 404，行为与改动前一致。

#### REALITY 的 dest / xver

节点保存接口（`/server/manage/save`）接受 `protocol_settings.reality_settings.dest` 和 `.xver`
（PROXY protocol 版本 0 / 1 / 2），只下发给 XrayR，不进订阅。后台表单没有这两个输入框，需要用 API 设置；
不填时 XrayR 回落到 `server_name:server_port`（端口为空按 443）。

#### 后台能选、但 XrayR 用不了的选项

前端编译自上游完整版，表单里有些选项节点后端并不支持。保存节点时会被拦下并给出提示：

| 选项 | 原因 |
|---|---|
| 多路复用（multiplex） | xray-core 不支持 sing-box 的 smux / yamux / h2mux，订阅下发后客户端连不上 |
| ECH | XrayR 未接入 ECH，订阅下发后客户端握手失败 |
| 自定义出站 / 自定义路由 | XrayR 不读取，配置不生效 |
| 路由规则中的 dns / direct / proxy | XrayR 只执行 block（阻断） |
| 传输 h2 / kcp / quic、SS 加密 aes-192-gcm / 2022-blake3-chacha20、flow xtls-rprx-direct / splice | xray-core 或 XrayR 不支持，节点起不来 |
| SS 插件 v2ray-plugin 等、obfs=tls | 只支持 simple-obfs 的 http 模式（`plugin=obfs`，`plugin_opts=obfs=http;obfs-host=…`，参数不能为空） |
| XHTTP mode 不在 auto / packet-up / stream-up / stream-one 内 | XrayR 构建失败 |
| 证书配置的 self / content 模式 | XrayR 用本地 CertConfig，面板证书配置只用于比对告警 |

其中多路复用和 ECH 即使存量节点还开着，订阅也不会再下发（`ServerService::stripUnsupportedClientFeatures` 兜底）。
其余选项要到下次编辑保存时才会被校验，可以先用 SQL 找出来（SQLite）：

```sql
SELECT id, name FROM v2_server
WHERE json_extract(protocol_settings, '$.multiplex.enabled') IN (1, 'true')
   OR json_extract(protocol_settings, '$.tls_settings.ech.enabled') IN (1, 'true')
   OR (custom_outbounds IS NOT NULL AND custom_outbounds NOT IN ('null', '[]', '{}'))
   OR (custom_routes IS NOT NULL AND custom_routes NOT IN ('null', '[]', '{}'));
```

### 订阅链接

`https://你的域名/s/<用户 token>`，token 在用户编辑页能看到，或：

```bash
docker exec xboard php -r '
$d = new PDO("sqlite:/www/.docker/.data/database.sqlite");
foreach ($d->query("select email, token from v2_user") as $r) echo $r["email"], " -> /s/", $r["token"], "\n";'
```

按 UA 自动适配格式：`General` · `Clash` · `ClashMeta` · `SingBox` · `Surge` ·
`Surfboard` · `Loon` · `QuantumultX` · `Shadowrocket` · `Stash` · `Shadowsocks`。

---

## 内部机制

读懂这几条，出问题基本能自己定位。

### 用户能不能连上节点，只看四个字段

`User::scopeServiceAvailable()` 是节点下发、订阅和用户自助共用的唯一可用性条件，
`ServerService::getAvailableUsers()` 只是再叠加权限组：

```php
where('banned', 0)
where(fn ($q) => $q->whereNull('expired_at')->orWhere('expired_at', 0)->orWhere('expired_at', '>=', time()))
where(fn ($q) => $q->whereNull('transfer_enable')
                    ->orWhere('transfer_enable', 0)       // NULL / 0 都不限量
                    ->orWhereRaw('(COALESCE(u, 0) + COALESCE(d, 0)) < transfer_enable'))
// 节点接口再 whereIn('group_id', $node->group_ids)
```

`transfer_enable` 为 `NULL` 或 `0` 都不限量；负数是无效额度，不会被当成不限量。
`UserService::isAvailable()` 与订阅入口复用同一条件，旧库永久用户、不限量用户不会再出现
「XrayR 能拉到但订阅 403」或「订阅能拿节点但后端没有这个用户」。表单写入也收紧为非负整数。

**`plan_id` 一次都不出现。** 四个条件任一不满足，节点就看不到这个人，
表现为「面板里有用户、XrayR 日志也正常、但客户端就是连不上」。

另外两个开关作用在节点上：节点 `enabled = false` 或有限额度 `u + d >= transfer_enable` 时，
`config/user` 都返回 `410 + X-Node-State: disabled`，XrayR 停止该节点；恢复启用或重置节点流量后自动重新上线。
`push` 仍放行用于回收停机前最后一段流量。订阅同时过滤禁用节点和额度已满节点。
节点的 `u` / `d` 由 `TrafficFetchJob` 按「本批流量 × 节点倍率」累加，后台「重置节点流量」清的就是它。

> `push` 整批严格校验 UID 和上下行流量必须为非负整数，负数、浮点、布尔、科学计数法或混入非法项会返回
> HTTP 422，不再“静默丢一部分却回复成功”。流量 Job 在一个数据库事务中更新用户与节点计数，失败重试
> 不会留下半提交；`tries=3`、`backoff=5`。权限组存储统一为字符串 ID 数组，并兼容 SQLite 旧数据中的数字 ID。

### `expired_at`：`0` 与 `NULL` 都表示永久

| 值 | 含义 | 能否连上 |
|---|---|---|
| `NULL` | 永久有效（`orWhere(..., null)` 会转成 `IS NULL`） | ✅ |
| `0` | 永久有效（V2Board 传统语义，`orWhere('expired_at', 0)` 显式放行） | ✅ |
| 未来时间戳 | 到期前有效 | ✅ |
| 过去的时间戳 | 已过期 | ❌ |

旧库里有大量 `expired_at = 0` 的用户，早先的查询只认 `>= time()` 和 `NULL`，会把这批人全部挡在节点之外；
`getAvailableUsers()` 现在额外放行 `0`。分配订阅时 `applyPlan()` 统一写成 `NULL`，两种写法都能连。

### 订阅（plan）只是模板

订阅管理页已经删了，但「分配订阅」这个动作保留 —— 它是用户拿到 `group_id` 的**唯一途径**
（用户表单里没有 `group_id` 字段，`UserUpdate` 也不收它）。

`v2_plan` 提供的是一组默认值，分配时被抄到用户行上：

| 套餐字段 | 落到用户字段 |
|---|---|
| `group_id` | `v2_user.group_id` |
| `transfer_enable` | `v2_user.transfer_enable` |
| `speed_limit` / `device_limit` | 同名字段 |
| （套餐自身不带到期时间概念） | `v2_user.expired_at = NULL` |

逻辑在 `app/Observers/UserObserver.php` 的 `applyPlan()`，`plan_id` 变更时自动触发。

安装时幂等创建一条默认订阅：

| 字段 | 值 |
|---|---|
| 名称 | 章鱼哥专属 |
| 流量 | 100 TB（`109951162777600` 字节） |
| 权限组 | 库里第一个权限组（没有则建「默认分组」） |
| 重置方式 | `2` = 不重置 |
| 到期 | 无 |

想加新套餐直接往 `v2_plan` 插行，字段参考 `app/Models/Plan.php` 的注释。
`transfer_enable` 写 `0` 即不限量。

> ⚠️ `plan.reset_traffic_method` 目前**只是标记**。
> `TrafficResetService` 读的是全局设置 `reset_traffic_method`，
> 真正让流量不重置的是 `expired_at = NULL`（该方法里 `expired_at === null` 直接返回）。

### 为什么留着 `StubController`

前端 dist 编译自上游完整版，硬编码了约 90 个**已删模块**的接口。
其中 `/server/machine/fetch` 在**节点管理页**（保留页）被以 60 秒间隔轮询。

所以 `StubController` + `AdminRoute.php` 末尾的通配路由必须保留，否则后台每 60 秒刷一次 404。

> 机器节点集群已移除：`v2_server.machine_id` 字段与外键仍在（为兼容迁移），但没有任何功能依赖它，
> 节点编辑页的「机器」选项请留空。

- 列表类 action → `[]`
- 写操作类 → `true`
- 其余 → `{}`

> ⚠️ 路由定义**不能同路径写两条**，Laravel 后者会覆盖前者。
> 具体路由（如 `plan/fetch`）必须写在通配 stub **之前**。

### 后台菜单

侧边栏只留三组，其余入口在构建镜像时就从前端 dist 里摘掉了：

```
系统管理 → 系统配置
节点管理 → 节点管理 / 权限组管理 / 路由管理
用户管理 → 用户管理
```

原来有但已移除：仪表盘 · 订阅管理 · 工单管理 · 服务器管理 · 插件管理 ·
主题配置 · 公告管理 · 支付配置 · 知识库管理。

访问 `/` 会自动重定向到「节点管理」。

### 前端是产物级手术，不是源码重建

`public/assets/admin/` 是上游编译好的 dist（混淆单文件 `index-*.js`），
**前端源码不在本仓库**。改菜单只能对 dist 做外科手术：

```bash
python strip_admin_ui.py            # dry-run，预览变更
python strip_admin_ui.py --apply    # 执行，自动备份 .bak-menu-removal
```

脚本原理（两个变量名是混淆后的固定值，换 dist 可能要重新确认）：

| 变量 | 含义 |
|---|---|
| `Vlt` | 菜单数组 |
| `zQe` | 路由树（`const HQe=(zQe=[...`） |

改菜单时**必须同时删路由**，否则直接敲 URL 还能进。
根 `index:!0`（默认落地页）必须改成 `<Navigate>` 重定向，直接删会白屏。
每次替换前都做 `count == 1` 唯一性断言。

---

## 运行时

### 常驻进程与队列模式

容器 PID 1 是轻量 shell supervisor（`.docker/supervise.sh`），不再安装 Python `supervisord`。
它负责拉起子进程、透传停止信号，并在 Octane/队列等必要子进程异常退出时结束容器，让 Docker 的
`restart` 策略重启。各组件：

| 进程 | 是否默认启动 | 作用 |
|---|---|---|
| `octane:start` | 是 | HTTP 服务（Swoole master/manager/task worker/app worker）+ 定时任务调度 |
| `redis-server` | 是（`ENABLE_REDIS=true`） | 缓存、锁、流量队列；仅 Unix socket，关闭 RDB，`maxmemory 128mb / noeviction` |
| `queue:work` | 否（compose 默认内联） | 单进程直消费 `traffic_fetch,default`；适合推送频繁或用户较多的部署 |
| `horizon` | 否（需显式开启） | 旧 Horizon 模式；master + supervisor + 每队列 worker 内存开销最大 |
| `caddy` | 否（`ENABLE_CADDY=false`） | 只有使用镜像内置反代时才启动 |

`traffic_fetch` 是精简版唯一队列。`compose.image.yaml` 面向单租户，设置
`QUEUE_CONNECTION=sync` + `ENABLE_QUEUE_WORKER=false`，`TrafficFetchJob` 在 `push` 请求内同步完成，
少一个常驻 PHP worker。**用户多、上报频繁或要求 HTTP 快速返回时**，删掉 `QUEUE_CONNECTION=sync`，
改成 `ENABLE_QUEUE_WORKER=true`（可选 `QUEUE_WORKER_MEMORY_MB=64`），即多一个独立消费者，不阻塞 HTTP。
`ENABLE_HORIZON=true` 仍可回退旧模式，但不要和 `ENABLE_QUEUE_WORKER=true` 同时消费同一队列。

#### 实测内存（131 测试机，Docker 29.10，2 CPU / 512 MiB 限制，SQLite + Redis，外置 Caddy 关闭）

测试方法：从镜像新建容器 → `curl` 首页确认 HTTP 200 → 静置 10 秒 → `docker stats --no-stream`。
`docker stats` 含可回收 page cache，会随重启/容器内诊断命令波动；下面是同一环境下新建容器的稳态对比：

| 镜像/模式 | 队列进程 | `docker stats` | 相对旧默认 |
|---|---|---:|---:|
| 旧版 `minimal` | Horizon master + supervisor + worker | 314–334 MiB | 基线 |
| 新版 `minimal` | 单进程 `queue:work --memory=64` | **198 MiB** | 约 −116 MiB（−37%） |
| 新版 `minimal` + compose 默认 | 无（`sync` 内联） | **150–164 MiB**（多次新建容器） | 约 −150～−184 MiB（−48%～−55%） |
| 同上，`docker restart` 后再次静置 | 无 | 124.1 MiB | page cache 已稳定时的参考值 |

抹掉 Horizon 后单容器先从约 314 MiB 降到 179 MiB；再去掉 Python supervisor（约 24 MiB）、把
Octane cache table 从 `1000×8192 B` 降到 `32×512 B`、并用轻量队列/内联后达到上表结果。
`OCTANE_GARBAGE_MB=48` 和 `queue:work --memory=64 --max-time=3600 --max-jobs=10000` 用于长时间运行
时更早回收/重启，避免 RSS 慢慢爬升；真正大流量场景应选独立 worker 模式并自行增加资源。

> **不要设 `OCTANE_TASK_WORKERS=0`**。实测 351.8 MiB → 390.9 MiB：Swoole 把 0 当成"未设置"，
> 退化成 `task_worker_num = worker_num`，反而多一个 worker。要省内存就设 `1`（默认）。

> 容器没有 cgroup 内存上限时，entrypoint 按 `MemAvailable` 与 `MEM_FALLBACK_MIB`（默认 1024）两者较小值
> 估预算。想让自动调参按真实配额算，给容器加 `mem_limit`（例如 `mem_limit: 1g`），它会据 cgroup v2
> 的 `memory.max` 重新计算。

> `UniProxy/user` 序列化大用户列表时会临时取消内存上限。Octane worker 常驻，
> `app/Listeners/RestoreMemoryLimit.php`（注册在 `config/octane.php` 的 `WorkerStarting` / `RequestTerminated`）
> 负责在请求结束后恢复原值。改动 `config/octane.php` 的监听器时别把它删掉。

### 定时任务

**由 Octane 的 tick 驱动，不要再挂 `schedule:work` 或配 cron。**

`app/Providers/OctaneServiceProvider.php` 里注册了一个 30 秒的 Swoole 定时器：

```php
Octane::tick('scheduler', function () {
    $lock = Cache::lock('scheduler-lock', 30);
    if ($lock->get()) {
        try { Artisan::call('schedule:run'); } finally { $lock->release(); }
    }
})->seconds(30);
```

所以定时任务是**进程内**跑的，`ps` 里看不到独立的调度进程 —— 别据此判断它没工作。
真要验证，抓 Redis 命令流看有没有拿锁：

```bash
timeout 36 docker exec xboard redis-cli -s /data/redis.sock MONITOR 2>&1 \
  | grep -i 'scheduler-lock' | head
```

| 任务 | 频率 | 作用 |
|---|---|---|
| `reset:traffic` | 每分钟 | 按 `next_reset_at` 重置到期用户的流量 |
| `reset:log` | 每天 | 清理 3 个月前的审计日志 |
| `cleanup:online-status` | 每 5 分钟 | 清理 Redis 过期后残留的在线计数 |

```bash
docker exec xboard php /www/artisan schedule:list
```

> 三条任务都带 `onOneServer()` + `withoutOverlapping()`，多个 Octane worker
> 同时触发也只会执行一次（走 Redis 锁）。
> 非 Docker 部署没有 Octane 时，才需要自己配 cron 或 `php artisan schedule:work`。

### 改代码后怎么生效

**PHP 代码和前端 dist 都在镜像里**，只有 `.env` / `.docker/.data` / `storage/logs` /
`storage/theme` / `plugins` 是挂载的宿主机目录。

三条路，按场景选：

```bash
# 1. 临时调试：塞进容器，重启即生效（重启后丢失）
docker cp app/xxx.php xboard:/www/app/xxx.php
docker exec xboard php /www/artisan optimize:clear
docker compose -f compose.image.yaml restart xboard

# 2. 正式发布：推到 master，GitHub Actions 构建新镜像（约 3-6 分钟）
git push origin master

# 3. 服务器拉新镜像（数据不会丢，全是 bind mount）
docker compose -f compose.image.yaml pull && docker compose -f compose.image.yaml up -d
```

> 改了 `.docker/` 或 `Dockerfile` 会让构建缓存失效，单次构建会慢到 6-10 分钟。

---

## 目录结构

```
app/
├── Console/Commands/     xboard:install / reset:traffic / reset:log / cleanup:online-status
├── Http/
│   ├── Controllers/
│   │   ├── V1/Server/    UniProxyController ← XrayR 对接（核心：config / user / push / alive / status）
│   │   ├── V1/Client/    订阅下发
│   │   ├── V1/Passport/  登录注册
│   │   ├── V1/User/      用户自助
│   │   ├── V2/Admin/     后台管理 API + StubController（降级路由）
│   │   └── V2/Client/    App 配置
│   ├── Middleware/       Server（XrayR 鉴权 + 节点禁用信号）· Admin · User · Client
│   ├── Requests/         Admin / Passport / User / Staff 四套表单校验（ServerSave 拦截 XrayR 不支持的节点配置）
│   └── Routes/           V1 / V2 路由定义
├── Models/               User / Plan / Server / ServerGroup / ServerRoute /
│                         TrafficResetLog / Setting / Plugin / AdminAuditLog
├── Listeners/            RestoreMemoryLimit（Octane worker 内存上限复位）
├── Observers/            UserObserver ← applyPlan() 在这里
├── Protocols/            订阅格式渲染（11 种，动态扫描加载，勿删）
├── Services/
│   ├── ServerService.php        节点配置与用户下发、订阅节点列表
│   ├── NodeReportService.php    XrayR 在线 / 负载 / 同步状态上报
│   ├── TrafficResetService.php  流量重置
│   ├── AuthService.php          会话与鉴权
│   └── Plugin/                  插件钩子系统
├── Support/              Setting（带 Redis 缓存）· ProtocolManager
└── Jobs/                 TrafficFetchJob（用户与节点流量落库）

.docker/                  Dockerfile 配套（supervise.sh / caddy / entrypoint）
compose.image.yaml        唯一的部署文件
public/assets/admin/      后台面板 dist（前端源码不在此仓库）
docs/slimming-report.md   精简过程记录
strip_admin_ui.py         后台菜单裁剪工具
```

---

## 踩坑

**1. `docker compose pull` 卡住 / 报 `DNS: transient error`**

容器 DNS 不通（拉 `ghcr.io` 最明显）。写 `/etc/docker/daemon.json`：

```json
{ "dns": ["223.5.5.5", "119.29.29.29", "8.8.8.8"] }
```

然后 `systemctl restart docker`。宿主机 DNS 走透明代理（返回 `198.18.x.x`）时同样需要。

**2. `xboard:install` 跑完没输出、`.env` 还是空的**

数据库里已有表。安装程序检测到数据会问「是否清空」，**非交互环境下默认选退出**，
静默返回且不报错。重来：

```bash
rm -f .docker/.data/database.sqlite*
rm -f .env && touch .env
```

**3. 容器起来但 Octane 反复重启，日志报 `MissingAppKeyException`**

`.env` 里没有 `APP_KEY`。手动写的 `.env` 不完整，必须走官方安装命令
（它会生成 key 并写入 `INSTALLED` 标记）。

**4. 刚 `up -d` 完立刻访问是 404 / 打不开**

Octane 还没就绪。等 30-60 秒。`docker logs` 里出现
`octane_00 entered RUNNING state` 才是真正可用。

**5. XrayR 一直 `422 Invalid token`**

`v2_settings` 里没有 `server_token`，`admin_setting()` 返回 `null`，
而中间件是 `$value !== admin_setting('server_token')` —— 任何 token 都不等于 `null`。
手工补：

```bash
T=$(openssl rand -hex 24)
docker exec -e T="$T" xboard php -r '
$d = new PDO("sqlite:/www/.docker/.data/database.sqlite");
$d->prepare("insert into v2_settings (name,value,created_at,updated_at) values (?,?,?,?)")
  ->execute(["server_token", getenv("T"), time(), time()]);'
docker exec xboard php /www/artisan cache:clear
```

**6. 用户显示正常但客户端连不上**

按[四个字段](#用户能不能连上节点只看四个字段)逐条对。最常见是 `group_id = NULL`
（节点 `group_ids` 是 `["1"]`，匹配不上）、`banned = 1`，或 `expired_at` 是过去的时间戳。

```bash
docker exec xboard php -r '
$d = new PDO("sqlite:/www/.docker/.data/database.sqlite");
foreach ($d->query("select id,email,plan_id,group_id,expired_at,transfer_enable from v2_user") as $r)
  echo implode("|", [$r["id"],$r["email"],$r["plan_id"],$r["group_id"],$r["expired_at"],$r["transfer_enable"]]), "\n";'
```

---

## 环境要求

- PHP ≥ 8.2（`redis` / `sqlite3` 或 `pdo_mysql` / `bcmath` / `pcntl`）
- Redis（缓存 + 队列）
- SQLite / MySQL / PostgreSQL 任选

Docker 部署这些都已在镜像里，无需宿主机安装。

---

## 回滚

精简过程按批次提交，每步可独立回退：

```bash
git log --oneline                        # 查看批次
git checkout <commit> -- <路径>          # 恢复单个文件
git checkout d9ede6f -- .                # 全量恢复到精简前基线
```

| 提交 | 内容 |
|---|---|
| `d9ede6f` | **baseline：精简前基线快照**（完整版全量代码） |
| `1df2bdc` | 批次 1：删除 plugins-core 支付插件与 PaymentInterface |
| `44db83d` | 批次 2：收窄 XrayR 接口层 |
| `ad293ad` | 批次 3：核心链路解耦（流量落库路径收敛） |
| `6aa90e3` | 批次 4a：删除交易类模块 |
| `149bac2` | 批次 4b：删除运营类模块 |
| `c08bda1` | 批次 4c：删除通知类模块 |
| `7149395` | 批次 4d：删除统计 / 更新 / 备份 / 多主题 |
| `a393c81` | 批次 4e：路由清理与收尾 |
| `72abdc7` | 批次 5：协议收窄 11 → 3 |
| `7fbd082` | 批次 6：依赖与配置收尾 |

> ⚠️ 仓库历史曾用 `git filter-repo` 重写过（移除 `.workbuddy-ai`），
> 重写前的旧哈希已失效，以本表与 `git log` 为准。

---

## 许可

MIT，同上游 [cedar2025/Xboard](https://github.com/cedar2025/Xboard)。

> 个人自用版本，不提供技术支持。上游功能请参考官方仓库。
