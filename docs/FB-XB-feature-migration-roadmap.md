# FB → XB 功能迁移清单

更新日期：2026-12-10

## 目标与约定

以本地 FBoard（`../Fboard`）为参考，逐项评估可迁移到当前 Xboard 的功能。每项功能先确认 XB 是否已有等价实现，再独立审查代码、数据库迁移、MySQL/PostgreSQL 差异和回滚方式；通过本地验证后再合并。此清单是路线图，不表示待评估项目已经获准或已经迁入。

PHP / Laravel 升级作为第一项基础升级单独完成，不与后续业务功能混在一起。迁移任何带数据库变更的功能时，必须同时验证 PostgreSQL 和 MySQL。

## 当前状态

| 顺序 | 功能 | 状态 | 说明 |
| --- | --- | --- | --- |
| 0 | PHP 8.3 + Laravel 13 | **已完成并推送** | 分支 `feature/laravel13-php83` 已推送到 GitHub。Composer 锁定 Laravel 13；本地 PHP 8.3.36、Artisan 启动、Composer 平台依赖、PostgreSQL 连接、Redis 连接及路由加载均已验证。`zing` 是空数据库，没有迁移记录属于预期情况。Docker 镜像尚未本地构建验证（Docker daemon 未运行）。 |
| 1 | PostgreSQL 兼容与性能审计 | 待开展 | 作为后续功能迁移的共同门槛，优先检查查询、索引、迁移和批处理在 PostgreSQL 的行为。 |
| 2 | 可插拔协议定义与节点扩展 | 待评估 | FB 有 `ProtocolDefinitionRegistry`、协议插件接口和定义 API；XB 已有协议管理、订阅协议实现及 CoreProtocols 插件。重点比较动态定义、节点配置构造和新增节点类型的收益，不整体替换 XB 的协议实现。 |
| 3 | 证书模板 / 网络配置模板 | 待评估 | FB 有证书模板与网络设置模板相关模型、控制器和迁移；当前 XB 未找到等价模板模块。需要评估管理端交互、敏感证书材料的存储方式及 PostgreSQL/MySQL 迁移。 |
| 4 | 搜索拼音索引 | 待评估 | FB 用 `HasPinyinSearch`、`PinyinHelper` 和补建命令，为多类管理数据生成全拼/首字母搜索字段。XB 当前没有相同的通用 trait/回填命令。先确认后台搜索痛点；`LIKE '%词%'` 的性能收益需实测，不能只因新增列就视为索引优化。 |
| 5 | 登录记录与安全加固 | 待评估 | FB 增加登录日志以及安全响应头、维护模式和超级管理员中间件等实现。先逐项核对 XB 已有认证/权限边界，再决定是否引入；不直接复制权限逻辑。 |
| 6 | 工单操作增强 | 待评估 | FB 有工单消息机器人标记、编辑/撤回时间等扩展。先明确客服工作流与审计要求，再评估数据兼容、操作权限和用户可见行为。 |
| 7 | 支付、余额与提现扩展 | 暂缓审计 | FB 有付款 UUID、回调、余额充值和提现相关变化。XB 的支付代码（含当前 ePay/eZPay 修改）涉及资金入账；逐项核对幂等、签名、状态机和账务一致性后才考虑迁移，禁止直接覆盖。 |
| 8 | 其他升级迁移 | 按需拆分 | FB 的表结构调整、数据回填和小修复逐个映射到 XB。先确认是否为 XB 已修问题、是否仍适用，再评估迁移窗口与回滚。 |

## XB 已有、暂不重复迁移

| 能力 | XB 位置 / 依据 | 处理方式 |
| --- | --- | --- |
| 机器与节点绑定、机器 WebSocket 同步 | `app/Models/ServerMachine.php`、`app/Services/NodeSyncService.php`、`app/Http/Controllers/V2/Admin/Server/MachineController.php`、`2026_04_11_000001_add_machine_support.php` | 后续只对比 FB 的增量实现和缺陷修复。 |
| 流量重置记录 | `app/Models/TrafficResetLog.php`、`app/Services/TrafficResetService.php`、`2025_06_21_000002_create_traffic_reset_logs_table.php` | 不重复引入基础日志；比较 FB 是否有额外审计或批处理改进。 |
| 管理端服务器批量替换 | `app/Http/Routes/V2/AdminRoute.php` 中的 `batchReplace` 路由及 `ManageController` | 只对比输入校验、事务和数据库兼容性。 |
| 现有订阅协议输出 | `app/Protocols/` 与 `plugins-core/` | 保留 XB 现有实现；协议插件化作为独立架构评估。 |
| 统计批量写入 | `app/Support/TrafficBatch.php` 及统计任务中的 PostgreSQL 分支 | 当前已有批量流量更新；优先做 PostgreSQL 正确性/性能验证，不照搬重复实现。 |

## 单项迁移的检查步骤

每一项单独开分支或独立提交，并按以下顺序记录结论：

1. 在 FB 和 XB 中定位实现、相关提交、调用入口和测试覆盖。
2. 确认 XB 是否已有等价能力，以及 FB 的实现解决了什么具体问题。
3. 列出 PHP/Laravel 依赖、后台 API、数据表/索引和配置变化；标明是否涉及 UI。
4. 检查 MySQL 与 PostgreSQL 的 SQL、迁移语法、唯一约束、JSON 操作和事务行为。
5. 编写或更新针对该功能的验证；在本地 MySQL 与 PostgreSQL 环境分别验证。
6. 检查日志、权限、并发、重试、回滚和现有用户数据兼容。
7. 验证通过后提交该功能，再更新本清单状态和验证结果。

## 本次基础升级验证记录

- 运行时：PHP 8.3.36；框架：Laravel 13.46.0。
- Composer 平台依赖检查通过，`php artisan --version` 与路由列表正常。
- ServBay PostgreSQL 17 与 Redis 7 均可连接；`zing` 数据库为空，未执行数据迁移。
- `git diff --check` 通过。
- Docker 镜像构建未运行：本机 Docker daemon 当时未启动；CI 构建仍需覆盖镜像验证。
