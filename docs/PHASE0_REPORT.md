# Phase 0 — 发现与兼容性验证报告

日期：2026-12-04
状态：**研究完成，真机安装验证待执行**
对应：`docs/ROADMAP.md` Phase 0；`AGENTS.md` Workflow "Before coding"

---

## 1. 结论摘要

| 项目 | 结论 |
| --- | --- |
| 目标版本 | 支持 Unraid **7.2 / 7.3 / 7.4**；主测 7.4.1。6.12 及更早已 EOL，不支持 |
| 运行时 | PHP 8.4（7.3.4+ 起）；DOM / libxml / JSON 可用，Zip 需真机确认 |
| 插件形态 | 标准 PLG + `/usr/local/emhttp/plugins/<name>/` 页面；**无需修改核心文件** |
| 鉴权 | 继承 WebGUI 会话；POST 必须携带 `csrf_token` 表单字段（非仅 header） |
| 模板目录 | `/boot/config/plugins/dockerMan/templates-user/`，已由多来源交叉确认 |
| 模板格式 | `Container version="2"`；`Config` 同时有属性和文本节点；存在大量未文档化元素 |
| 阻塞项 | 无。Phase 1 可开工；真机安装/卸载验证需在测试机上补做 |

---

## 2. 研究方法

1. 官方发布说明与文档（unraid.net/blog、docs.unraid.net 发行说明）
2. 社区插件开发文档（plugin-docs.mstrhakr.com，声明校验于 7.2.3）
3. Unraid 官方论坛安全指南（2025-01 插件安全贴）
4. 真实模板抓取：`johanohly/AirTrail`、`binhex/docker-templates`（共 3 份，已入语料库）
5. 本地 PHP 8.4.1 CLI 对插件页面与解析逻辑做语法检查 + 冒烟测试

---

## 3. 版本与运行时

### 3.1 版本现状（截至 2026-12）

| 版本 | 状态 | 说明 |
| --- | --- | --- |
| 7.4.1 | 当前稳定 | 2026-11-20；多自定义网络、Docker 内存限制字段 |
| 7.3.6 | 仅安全更新 | 2026-11-20 |
| 7.2.9 | 仅安全更新 | 2026-10-23，建议升级 |
| 7.1.4 / 7.0.1 / 6.12.15 | EOL | 不纳入支持矩阵 |

**决定**：`min="7.0.0"` 写入 PLG（不设 `max`，避免版本比较误判未来 7.10）；验收矩阵按 7.2.9 / 7.3.6 / 7.4.1 三档执行。

### 3.2 PHP 与扩展

- 7.3.4 与 7.4.x 携带 **PHP 8.4.27**（含两个 CVSS 9.2 RCE 修复）。
- 7.2 / 7.3 早期版本 PHP 8.2/8.3 — **假设 A1**：所有支持版本 ≥ PHP 8.2。
- DOM 与 libxml 必然存在（Unraid 自身用 XML 解析 cfg），**假设 A2**：`ext-dom`、`ext-libxml`、`ext-json` 在全部目标版本启用。
- `ext-zip` 用于 Phase 3 ZIP 导出，**假设 A3**：需真机确认（诊断页已内置检测行）。
- 语言特性基线：PHP 8.2（枚举、readonly class、`str_contains` 等可用；已避免 8.3+ 专有特性）。

---

## 4. 插件集成约定（已验证）

### 4.1 PLG 文件

- 根元素 `<PLUGIN>`，属性大小写敏感：`name` / `version` 小写，`<FILE>` 的 `Name` / `Run` 混合大小写。
- `<!DOCTYPE PLUGIN [ <!ENTITY ...> ]>` 实体用于复用路径与版本。
- `<FILE>` 三种形态：`Name` + `<URL>` 下载（配 `<SHA256>`/`<MD5>`）、`Name` + `<INLINE>` 直接写入、`Run="/bin/bash"` + `<INLINE>` 执行脚本。
- 版本号惯例 `YYYY.MM.DD`；`launch="MenuSection/PageTitle"` 决定安装后跳转页。

### 4.2 页面文件

- 路径 `/usr/local/emhttp/plugins/<name>/`，页面文件 PascalCase + `.page`。
- `.page` = 头部元数据 + `---` + 内容；头部 `Menu` / `Title` / `Icon`，可选 `Cond`、`Tabs`。
- 同名 `.php` 可被 `.page` include；也可直接在 `.page` 内写 PHP。
- 菜单位置：`Tools`（Tools 页签）或 `Settings`；排序用 `Menu="Tools:50"` 或文件名后缀。

### 4.3 鉴权与 CSRF（关键细节）

- 插件页面自动处于 Unraid 登录态之后，**无需自行实现登录校验**；但每个状态变更端点仍需服务端授权检查。
- CSRF token 来自全局 `$var['csrf_token']`（`/var/local/emhttp/var.ini`）。
- **实测约束**：WebGUI 的 `include/local_prepend.php` 只检查 `$_POST['csrf_token']` 表单字段；仅放 `X-Csrf-Token` header 会被拒（社区 issue #497 已证实）。前端必须用 `application/x-www-form-urlencoded` 或 `FormData` 提交。
- 安全基线（论坛 2025-01 指南）：GET 只读、变更走 POST、输出前 `htmlspecialchars()`、配置读取用 `parse_plugin_cfg()`。

### 4.4 卸载语义

- 默认卸载会移除 `/boot/config/plugins/<name>`。本项目需保留备份与设置，故 PLG 中不声明删除数据目录的脚本，并在文档中说明"卸载仅移除代码"。

---

## 5. 模板 XML 格式（真实样本验证）

### 5.1 已确认结构

```xml
<Container version="2">
  <Name>…</Name> <Repository>…</Repository> <Registry>…</Registry>
  <Network>bridge|host|none|<custom></Network>
  <Shell>sh|bash</Shell> <Privileged>false</Privileged>
  <Support>…</Support> <Project>…</Project> <Overview>…</Overview>
  <Category>Productivity: Tools:</Category>
  <WebUI>http://[IP]:[PORT:3000]</WebUI>
  <Icon>…</Icon> <TemplateURL>…</TemplateURL> <Requires>…</Requires>
  <Config Name="…" Target="…" Default="…" Mode="…" Description="…"
          Type="Path|Port|Variable|Device" Display="…" Required="…" Mask="…">当前值</Config>
</Container>
```

### 5.2 与现有文档不一致 / 文档未覆盖的点

| # | 发现 | 影响 |
| --- | --- | --- |
| F1 | `Config` **同时**有属性和文本节点，文本节点是"当前值"，常与 `Default` 相同；也存在自闭合无文本的写法 | 序列化必须两种形态都能还原，否则会改写用户配置 |
| F2 | `Display` 实测值 `always` / `advanced`；旧 wiki 另提 `hidden` | 校验器不能只接受白名单 |
| F3 | `Mode` 实测 `tcp` / `udp` / `rw` / `ro` / 空串 | Path 与 Port 的 Mode 语义不同，需分类型校验 |
| F4 | `Category` 是冒号结尾、空格分隔的列表（可多值） | 不能当单值字段编辑 |
| F5 | 大量未文档化元素：`Beta`、`PrivilegedReq`、`ExtraParams`、`Shell`、`GitHub`、`ReadMe`、`DonateText/Link/Img`、`Date`、`Changes`、`IconSecure` | 必须保留；不能进入"可编辑字段"白名单 |
| F6 | `Overview` 用 `&#13;` 表示换行 | 解析/序列化不得规范化掉实体 |
| F7 | **7.4 起模板支持多个自定义网络** | 模板 XML 可能新增多网络表示；解析器若按单 `Network` 处理有丢数据风险 → 列为最高优先级验证项 |
| F8 | `dockerMan` 的默认模板目录与 `templates-user` 是不同来源；UI 中用户模板显示为 `my-*` | 目录定位与文件命名需区分系统模板/用户模板 |
| F9 | 系统模板目录 `/boot/config/plugins/dockerMan/templates/` 同样存在，内容为 dockerMan 下载/内置模板 | 作为**只读第二根**纳入（策略禁止写入，非权限限制）；catalog 需标注 origin，同名时 user 优先 |

---

## 6. 交付物

```
tests/fixtures/xml/            13 个合成 fixture（含畸形、XXE、500 Config 大文件）
tests/fixtures/xml/real-world/ 3 份真实模板（AirTrail ×2、binhex Plex）
tests/fixtures/README.md       语料库说明与来源
tests/run.php                  可重复运行的测试入口（48 条断言，退出码 0/1）
plugin/template-studio.plg     自包含 PLG（INLINE 写入全部源文件，可本地安装）
plugin/source/…/TemplateStudio.page       入口页（Menu=Tools，只做 include）
plugin/source/…/src/Diagnostics.php       解析/扫描逻辑（纯函数，无输出）
plugin/source/…/src/DiagnosticsView.php   诊断页渲染（表现层）
plugin/source/…/api/ assets/              预留目录（Phase 1 起使用）
plugin/make-plg.sh             生成自包含 PLG（遍历 source 树）
plugin/build.sh                生成 txz 包（真实 xz，校验 magic）
docs/PHASE0_REPORT.md          本报告
docs/DEVELOPMENT.md            构建/安装/检查流程
```

### 6.1 验证结果（本地）

| 检查 | 结果 |
| --- | --- |
| PHP 语法（8.4.1 CLI） | 全部 `.php` / `.page` 无语法错误 |
| 诊断页冒烟渲染 | 通过；双根目录（用户读/写、系统只读）分别渲染；目录不存在时优雅降级 |
| 双根扫描 | 13/13 行正确标注 origin；缺失目录返回空集；符号链接跳过 |
| 13 个 fixture 解析 | 11 个 `ok`，`malformed-unclosed` 正确判为 `malformed` |
| XXE（本地文件实体） | **未解析**，`/etc/passwd` 内容未出现 |
| XXE（网络实体） | `LIBXML_NONET` 下不发起请求，文档仍可解析 |
| 外部 DTD（SYSTEM） | 不抓取，解析正常返回 |
| Billion-laughs 实体膨胀 | libxml 拒绝，判为 `malformed`，无内存暴涨 |
| 真实模板解析 | 3/3 `ok`，Config 数 4/7/14 |
| 空文件 / 纯空白 / BOM | `empty` / `empty` / `ok`（BOM 已标记），**不再触发 ValueError 致命错误** |
| 超大文件（>2 MiB） | `too-large`，读取前即拒绝 |
| PLG XML 合法性 | 通过 XML 解析校验（3 个文件嵌入） |
| txz 容器格式 | 真实 xz（magic `fd377a585a00`），非 gzip 误标 |
| `php tests/run.php` | 48 条断言全部通过（符号链接用例在 Windows 上跳过） |

---

## 7. Phase 0 退出标准核对

| 退出标准 | 状态 | 说明 |
| --- | --- | --- |
| 最小 PLG 在测试机安装/卸载干净 | ✅ 2026-12-05 完成 | 见 `docs/DEVICE_TEST_7.4.1.md`（111 断言） |
| 插件页加载且未修改核心文件 | ✅ 2026-12-05 完成 | 页面只写 `/usr/local/emhttp/plugins/template-studio/`，不触碰核心 |
| 模板目录识别 + 权限测试 | ✅ 2026-12-05 完成 | 诊断页 exists/readable/writable 三项在真机返回正常 |
| 版本 / 集成 API / PHP 能力确认 | ✅ 完成 | 见 §3、§4 |
| XML fixture 语料库 | ✅ 完成 | 16 份（13 合成 + 3 真实） |

> 上表已于 2026-12-06 更新：此前三项标为"⏳ 待真机"，与
> `docs/DEVICE_TEST_7.4.1.md` 记录的 2026-12-05 真机结果矛盾，按真机记录改为已完成。
> 仍未验证的项见该文档 §3（浏览器人工点击、CSP、Add Container 选择器、多网络 A4）。

---

## 8. 待验证假设清单

| ID | 假设 | 验证方式 | 风险 |
| --- | --- | --- | --- |
| A1 | 所有支持版本 PHP ≥ 8.2 | 诊断页 PHP 版本行 | 低 |
| A2 | `ext-dom` / `ext-libxml` / `ext-json` 全版本可用 | 诊断页扩展行 | 低 |
| A3 | `ext-zip` 在 7.2+ 可用 | 诊断页 Zip 行 | 中（Phase 3 依赖） |
| A4 | 7.4 多网络模板的 XML 表示 | 在 7.4 上建双网络容器，导出模板比对 | **高**（F7） |
| A5 | `Display="hidden"` 是否仍被接受 | 导入含 hidden 的模板观察原生 UI | 低 |
| A6 | 页面内 `_()` 翻译函数在插件页可用 | 真机页面无 fatal | 低 |
| A9 | `.page` 正文会先经 Markdown 处理 | 7.4.1 实测：未闭合 `?>` 时 `<?php` 被转义 → 需 `Markdown="false"` | **高**（已修复） |
| A10 | 页面 eval 上下文中的 `__DIR__` | 7.4.1 实测：指向 `DefaultPageLayout/`，须改用 Unraid 提供的 docroot 变量 | **高**（已修复） |
| A11 | CSRF token 的真实来源 | 7.4.1 实测：`var.ini csrf_token`（`state/var.ini`） | 低（已确认） |
| A7 | `launch="Tools/Template Studio"` 跳转正确 | 安装后自动跳转 | 低 |
| A8 | PLG `name` 与目录名一致的约束强度 | 安装后检查 `/boot/config/plugins/template-studio` | 低 |

---

## 9. 真机验证步骤（测试机执行）

1. 将 `plugin/template-studio.plg` 复制到 U 盘 `/boot/`。
2. WebGUI → Plugins → Install Plugin → 选择本地 `.plg` 安装。
3. 打开 Tools → Template Studio，记录：Unraid 版本、PHP 版本、DOM/libxml、Zip、模板目录三项状态、模板计数。
4. 在 Docker 页新建一个含 Path/Port/Variable/Device 的容器并保存，刷新诊断页确认计数 +1、`unknown nodes` 合理。
5. 卸载插件，确认：页面消失、`/usr/local/emhttp/plugins/template-studio` 已删除、用户模板文件仍在。
6. （A4）在 7.4 上创建挂两个自定义网络的容器，导出 `templates-user` XML，作为新 fixture 入库。

---

## 10. 风险与后续

| 风险 | 说明 | 处置 |
| --- | --- | --- |
| 7.4 多网络模板格式变化 | 直接影响解析/序列化保真 | Phase 1 首个任务即验证并补 fixture |
| Unraid 8 转向 Fedora 基础 | 官方已宣布 v8 基于 Fedora 变体 | 架构上避免依赖 Slackware 专有路径/工具；持续关注 |
| 插件命名空间 | `template-studio` 需与 CA 现有插件不冲突 | 发布前检索 CA |
| PLG 分发 | 当前为本地 INLINE 安装 | Phase 1 切换为 GitHub Release + SHA256 |

---

## 11. 下一步（Phase 1 建议顺序）

1. `FilesystemAdapter`（根目录白名单、realpath 校验、原子写）+ 单元测试 ✅
2. `TemplateCatalog`（列举/搜索/稳定 ID）+ revision（SHA-256）✅
3. `TemplateParser` / `TemplateSerializer`（DOM 保留未知节点，双形态 Config）✅
4. `BackupManager` + `TemplateWriter`（备份 → 临时文件 → 重解析 → 原子替换）✅
5. `TemplateValidator`（basic / compatibility / strict）+ `AuditLog` ✅
6. API 端点（CSRF 表单字段、错误码对齐 `docs/API_SPEC.md`）✅（11 个 action，含 validate/export/activity）
7. 模板列表 / Dashboard / 可视化编辑器 UI — 列表、搜索、新建、导入、源码编辑器（含损坏文件恢复）、备份恢复、最近操作 ✅；可视化字段编辑器 ⏳ Phase 2
8. 真机验证：安装/卸载、页面加载、CSRF ✅ 2026-12-05 于 Unraid 7.4.1 完成（111 断言，见 `docs/DEVICE_TEST_7.4.1.md`）；浏览器内点击流程与 CSP 仍待人工确认 ⏳
