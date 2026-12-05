# Unraid Template Studio — Agent Skills Pack

这是一套面向 **Unraid Template Studio** 的开发、测试、安全审查和 Community Applications（CA）发布辅助 Skill，适用于 Codex、WorkBuddy 及支持 `SKILL.md` 的 Agent 工作流。

## 包含内容

| Skill | 用途 |
|---|---|
| `unraid-plugin-development` | Unraid 插件结构、PLG 安装/升级/卸载、WebGUI 页面和兼容性 |
| `unraid-template-xml` | Docker template XML 读取、编辑、生成、校验与迁移 |
| `unraid-ca-publishing` | CA 仓库元数据、提交前检查、发布流程 |
| `unraid-plugin-security` | PHP、XML、文件系统、导入导出、备份恢复和供应链安全审查 |
| `unraid-plugin-testing` | PHPUnit、静态检查、XML/Shell 检查、CI 和实机验证 |

另含：
- `references/`：项目约定、CA 提交清单、Unraid 实机安全边界（本仓库放在 `docs/agent-skills/`）。
- `.agents/skills/unraid-ca-publishing/scripts/validate-ca-metadata.py`：本地 CA 元数据静态检查脚本。
- `.agents/skills/unraid-ca-publishing/scripts/check-release-consistency.py`：版本号、PLG URL 与发布文件一致性检查。
- `plugins/template-studio.xml` 与根目录 `ca_profile.xml`：CA 实际读取的元数据。仓库里只保留这一份，不要额外放空白模板副本——CA 会遍历仓库，重复的 `<Plugin>` 根元素可能生成两条列表。

在仓库根目录运行：

```bash
python3 .agents/skills/unraid-ca-publishing/scripts/validate-ca-metadata.py .
python3 .agents/skills/unraid-ca-publishing/scripts/check-release-consistency.py .
php tests/run.php community_apps
```

## 使用方法

### 方法 A：将 Skill 文件夹复制到项目

把 `skills/` 下需要的 Skill 目录复制到项目约定的 Agent Skills 目录。常见做法是：

```text
your-project/
└── .agents/
    └── skills/
        ├── unraid-plugin-development/
        │   └── SKILL.md
        └── unraid-template-xml/
            └── SKILL.md
```

如果你的 Agent 使用不同的 Skills 搜索目录，请按该 Agent 当前版本的文档放置。不要假定所有 Agent 都使用同一个目录。

### 方法 B：整套放在独立仓库

将本 ZIP 解压到独立仓库，再通过你所用 Agent 支持的方式引用/安装 `skills/` 子目录。不要直接把整个 ZIP 当作可执行插件安装。

## 推荐启用顺序

1. `unraid-plugin-development`
2. `unraid-template-xml`
3. `unraid-plugin-testing`
4. `unraid-plugin-security`
5. `unraid-ca-publishing`

开发功能时先读项目现有实现和测试，再决定是否需要改动。Skill 是工作方法和检查清单，不是 Unraid 官方规范的替代品。

## 项目基线与约束

此包按以下项目背景编写，使用时应先核对当前仓库是否仍符合：
- 项目：`wilcool/unraid-template-studio`
- 插件入口：`plugin/template-studio.plg`
- 插件源码：`plugin/source/usr/local/emhttp/plugins/template-studio/`
- 项目目标：原生 Unraid 插件，用于 Docker templates 的创建、编辑、校验、导入、导出、备份、恢复和比较。
- 已知测试环境基线：Unraid 7.4.1；本地 PHP 8.4。
- 插件数据目录约定：`/boot/config/plugins/template-studio/`。
- 插件程序目录约定：`/usr/local/emhttp/plugins/template-studio/`。

如果当前仓库布局、版本支持范围或目录约定与上述内容不一致，以当前仓库实际内容和用户明确要求为准，不要自动迁移路径。

## 强制安全边界

**Unraid 实机默认只读。** 未经用户在当前任务中明确授权，不得：
- 安装、卸载或升级插件；
- 重启 Unraid 服务、Docker、WebGUI 或主机；
- 覆盖、删除或迁移用户模板、配置、备份及其他数据；
- 执行会写入 `/boot/config/`、`/boot/config/plugins/`、`/mnt/user/` 或 Docker 配置的命令；
- 执行不明确是否有副作用的脚本。

可默认执行只读检查，例如查看版本、读取文件、列出目录、解析 XML、查看日志。对命令副作用不确定时，先解释并询问。

## 官方资料入口

- CA 文档：<https://docs.unraid.net/community-applications/>
- CA Repository XML：<https://ca.unraid.net/submit/help/repository-xml>
- CA Repository Info XML：<https://ca.unraid.net/submit/help/repository-info-xml>
- CA XML Field Reference：<https://ca.unraid.net/submit/help/xml-field-reference>
- CA 提交入口：<https://ca.unraid.net/submit/new>
- CA Starter Repository：<https://github.com/unraid/unraid-community-apps-starter>

在线规范可能变化。准备提交时必须重新查阅官方当前文档，并以 CA Submit 页面 Validate/Scan 的实际结果为准。
