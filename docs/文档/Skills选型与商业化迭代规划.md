# AIRS（AI-Agent-Paper）Skills 选型、商业化迭代规划与科研者功能全景图

> 记录时间：2026-12-11
> 定位：面向硕博研究生与科研工作者的「证据受控、双 Agent 异构核对、可导出成品」全链路 AI 科研与论文工作台。

---

## 一、战略决策：先跑通商业与 Skills，不做「造斧工厂」

1. **当前阶段不自研「多 AI 员工开发系统」**
   - 系统基础设施与商业化底座已齐备（热插拔双 Agent + 22 个 Skills 框架、知网/Zotero/PDF 分屏、Word 原生图表/三线表/公式/GB/T 7714 导出、统一 Token 倍率扣费、支付回调与超管后台）。
   - 当前核心瓶颈不在「写代码速度」，而在 **真实大模型跑通 Skills 的学术质量与付费转化验证**。
   - 现阶段应把「多员工协同」的精力直接投入到产品内的 **主写 Agent（`research_agent`）+ 只读异构核对 Agent（`verifier_agent`）** 质量打磨与真实论文验收上。
2. **统一平台 Token + 多模型折算倍率映射计费（已落地）**
   - 用户侧仅充值一种「统一平台 Token」，彻底消除多厂商汇率与定价心智负担。
   - 后台通过 `commercial_model_token_ratios` 维护每个模型的 `input_ratio` 与 `output_ratio`（精确匹配 > 前缀通配符 > 厂商通配符 > 全局 `*`），支持热修改与实时试算：
     $$\text{扣除统一 Token} = \max\Big(\lceil \text{raw\_in} \times R_{\text{in}} + \text{raw\_out} \times R_{\text{out}} \rceil,\ \text{min\_charge\_tokens}\Big)$$
   - 非流式与 SSE 流式调用（开启 `stream_options: {"include_usage": true}` + 字符估算兜底）均在调用后自动原子扣减并写入透明账单。

---

## 二、开源论文 / 科研 Skills 全面调研（2026 生态）

### 1. 全链路综合大库
| 开源仓库 | 规模与特点 | 可借鉴核心能力 | 协议 / 商用性 |
| --- | --- | --- | --- |
| `K-Dense-AI/scientific-agent-skills` | 177 个科学科研 Skill | `scientific-writing`（IMRAD 完整段落、禁止清单体、CONSORT/STROBE/PRISMA） | **MIT（可商用）** |
| `Orchestra-Research/AI-Research-SKILLs` | AI/ML 全栈研究技能库 | 顶会（NeurIPS/ICML/ICLR/ACL/AAAI）实验设计→分析→写作→投稿循环 | **MIT（可商用）** |
| `ShaishavMaisuria/research-paper-lifecycle-skills` | 42 个生命周期细粒度 Skill | `anonymize-paper`（双盲检查）、`preflight-check`（防 Desk Reject）、`fit-page-limit`、`triage-reviews`、`write-rebuttal` | **Apache-2.0（可商用）** |
| `Imbad0202/academic-research-skills` | 12-Agent 11 模式学术流水线 | 苏格拉底 `/ars-plan`、Style Calibration（个人文风校准）、Writing Quality Check | **CC BY-NC 4.0（禁商用，仅借鉴思路）** |
| `aniketkrs/research-paper` | 多角色全自动论文/综述 Skill | Evidence-first、缺证据强制标 `[CITATION NEEDED]` / `[UNVERIFIED]` | **MIT（可商用）** |
| `LeonChaoX/qinyan-academic-skills` | 187 个跨 18 学科 Skill | Nature 风格 5 件套（写作/润色/预审/图表/统计） | 需核对 LICENSE |

### 2. 中文论文 / 知网 / Zotero / 硕博学位论文专用
| 开源仓库 | 核心特色 |
| --- | --- |
| `qiaomiaojoe/ai-academic-workflow` | 中文期刊/综述/返修三工作流：`pxyv-search`、`lit-verify`（零容忍验真）、`lit-pyramid`（经典/核心/支撑三层文献金字塔）、`lit-pdf-zotero`、`journal-rank` |
| `bahayonghang/academic-writing-skills` | 专攻存量稿件精修与审计：`latex-thesis-zh`（GB/T 7714、中文硕博章节与盲审修改对照表）、`paper-audit`、`cover-letter`、`academic-defense-beamer` |
| `WenyuChiou/academic-writing-skills` | Evidence-locked（证据锁定）、`paper-review-zh-cn`（默认只审不改）、`.docx` 双向引用审计与 Track Changes |
| `qinky1234-sys/chinese-academic-paper-skill` | 知网/万方/维普/NoteExpress/EndNote/Zotero 导入；本科/硕士/期刊三种深度模式 |
| `Norman-bury/research-writing-skill` | 7 轮头脑风暴问答、文科/医学/法学分学科写作规范 |

### 3. 硬门禁 / 审稿 / 去 AI 味 / 国自然专题
| 开源仓库 | 核心特色 | 协议 |
| --- | --- | --- |
| `appautomaton/latex-arxiv-SKILL` | Issues CSV 驱动、未过门禁禁止写正文、逐条联网核验 `\cite{}` | 开源 |
| `AI4Scientist/nano-scientist` | `paper-review`（5 维对抗压测自审）、`paper-rebuttal`（分数诊断 + Champion 策略） | 开源 |
| `Dr-Lay/nsfc-humanizer` | 国自然 5 问审计 + 8 条一票否决红线；中英文去 AI 味 + 零依赖机械数字/引用校验脚本 | **MIT（可商用）** |
| `cangtianhuang/humanizer-academic-zh` | 短、准、省 Token 的中文学术论文去 AI 痕迹规则 | **MIT（可商用）** |
| `neverbiasu/awesome-research-skills` | 156 个经逐目录审核的学术 `SKILL.md` 总表（含 `Anti-Autoresearch` 法医级审计） | **CC0** |
| `fengmo11/awesome-paper-research-skills` | 中英双语论文工作流导航、顶刊分章节 Playbook、科学配色板、5 人审稿模拟小组 | **MIT** |

---

## 三、「集百家之所长」Skills 重构与 3 阶段迭代路线

### 标准化 5 段式 `SKILL.md` 规范（1,200~2,500 字黄金区间，兼顾强约束与省 Token）
1. 角色与权限边界（只读/可写隔离）
2. 铁律红线（零编造引用、零篡改数值、缺证据标 `[UNVERIFIED]`）
3. 分步执行协议
4. 反模式黑名单（禁用 AI 套话与流水账综述）
5. 输出契约与自检清单

### 迭代版本节奏
- **V1.0｜王牌闭环版（优先落地）**
  - 深度重写 6 个高频核心 Skill：`literature.matrix`（文献金字塔）、`review.write`（主题综合式综述）、`write.chapter` + `write.revise`（证据锁定与 IMRAD）、`write.humanize`（中英去 AI 味 + 数值引用零篡改）、`gate.evidence`（异构只读三门禁 + 防 Desk Reject）、`rebuttal.respond`（意见分级 + 盲审修改对照表）；
  - 新增 1 个高感知 Skill：`review.panel_5`（五人模拟审稿小组）；
  - 用真实双异构模型 Key 跑通 1 篇中文硕博论文 + 1 篇英文顶会论文，验收输出质量与 Token 账单。
- **V1.1｜机械校验 + 成本校准版**
  - 为 `write.humanize` 加上改写前后数字/统计量/`[@key]` 引用自动比对机械校验；
  - 依据真实调用数据校准各模型 `input_ratio / output_ratio` 与毛利率；
  - 补强其余 10+ 中低频 Skill 及 `anonymize-paper` 双盲隐私检查。
- **V1.2｜高客单价增购 + 种子付费验证版**
  - 上线高付费意愿专享 Skill：**国自然 NSFC 标书 8 红线审计**、**硕博盲审预审报告**、**个人文风校准（Style Calibration）**；
  - 接通正式收款，邀请 5~10 名真实硕博用户完整试跑一周并快速迭代。

---

## 四、当前系统给科研者提供的完整功能结构（基于现状盘点）

系统面向科研者划分为 **4 大一级菜单、15 个工作台模块 + 全局商业化权益中心**，完整覆盖从「0 到 1 选题」到「成稿排版、导师批注、投稿修回、组会答辩」的全过程：

| 阶段 / 模块 | 科研者什么时候用（触发场景） | 用户怎么操作（输入） | 系统给科研者什么产出（交付物） |
| --- | --- | --- | --- |
| **1. 选题发现** (`topic-discovery`) | 开题没方向、想判断课题有没有创新性或是否撞车 | 输入研究方向、关键词或初步想法，结合环境偏好 | 选题分析报告、研究空白（Gap）定位、可行性与创新点建议 |
| **2. 文献综述** (`literature-review`) | 需要快速摸清某领域脉络，准备开题报告或论文 Related Work | 检索 arXiv / OpenAlex / Semantic Scholar 或结合已有文献库 | 结构化文献综述草稿与真实可追溯文献脉络 |
| **3. 文献管理** (`user-literature`) | 日常收集、整理当前论文项目用到的 PDF、BibTeX 与参考资料 | 上传 PDF / BibTeX 或从公开学术库检索入库 | 当前论文专属「已验证参考文献库」（门禁白名单，防幻觉引用） |
| **4. 精读矩阵** (`reading-matrix`) | 读了十几篇文献脑子乱、需要横向对比方法/数据集/局限并提取可引用片段 | 上传 PDF、粘贴知网（NoteExpress/RefWorks/EndNote）/BibTeX/RIS、填 DOI 或 **一键同步 Zotero**；打开 **PDF 左右分屏**边看原文边记笔记 | 标准化精读对比矩阵（研究问题/方法/指标/局限/可引金句）、`[p.N]` 页码溯源、一键导出 `.bib` |
| **5. 实验方案** (`experiment-planning`) | 想法有了，需要设计严谨的 Baseline 对比、消融实验与评价指标 | 输入研究假设、约束条件与领域信息 | 可执行的实验设计方案、指标体系、消融矩阵与风险清单 |
| **6. 数据与出图** (`data-chart-lab`) | 跑完实验拿到一堆 CSV 原始数据，需要做统计显著性检验、画高清图、出三线表 | 上传/粘贴实验 CSV 数据，选图表类型与统计检验 | 自动均值/标准差/p 值统计结果、可预览高清科研图表、**Markdown 学术三线表**（并生成 `[[chart:ID]]` 供 Word 导出内嵌） |
| **7. 图表管理** (`figure-generation`) | 论文需要架构图、流程图、技术路线图等配图 | 输入配图需求或结构描述 | 论文配图素材与统一编号图表资产库 |
| **8. 论文写作** (`paper-writing`) | 正式动笔写分章正文、润色、去 AI 味、核对质量、请导师审阅并导出终稿 | ① 分章撰写并从右侧点击插入已验证 `[@key]` 引用；② 流式 AI 润色 / 扩写 / 精简 / 英译 / **学术去 AI 味**（Diff 对比审阅）；③ 一键启动 **长链路自主流水线**；④ 插入 `[[chart:ID]]` 与 `$$公式$$`；⑤ 随时查看/回滚 **历史版本快照**；⑥ 运行 **异构三门禁核对**；⑦ 生成免登录 **导师在线批注链接**；⑧ 上传本校 `.docx` 母版导出 | 可直接提交的 **Word (`.docx`) 终稿**（含原生高清 PNG 图表、OOXML 三线表、居中编号公式、GB/T 7714 参考文献、自动附带中英 AI 透明披露声明）、三门禁审计报告、导师逐章批注记录 |
| **9. 论文投稿** (`paper-submission`) | 初稿完成，准备选刊投稿、整理投稿材料包与格式合规检查 | 选择目标期刊/学位模板，核对投稿要求 | 投稿检查清单、格式规范对齐与投稿材料准备 |
| **10. 审稿修回** (`rebuttal`) | 收到期刊/会议审稿意见（Major/Minor Revision）或盲审意见，头大不知怎么逐条回复 | 录入 Reviewer 1/2/3 的逐条审稿意见 | 逐条专业 Rebuttal 回复草稿（含态度策略与正文修改联动），支持一键导出回复信 Word (`.docx`) |
| **11. 组会与汇报** (`course-report`) | 每周组会、论文精读分享、开题/中期/毕业答辩或课程汇报急需 PPT 与讲稿 | 选择汇报场景、输入标题/课题组与重点备注 | 结构化分页 PPT 大纲 + 逐页口播讲稿（Speaker Notes），**一键导出真实 `.pptx` 演示文稿** |
| **12. 我的论文** (`my-manuscripts`) | 同时推进多篇论文（如 1 篇小论文 + 1 篇毕业大论文）需要隔离管理 | 新建、切换、归档论文项目 | 多篇论文独立上下文、独立文献库与独立版本资产 |
| **13. 环境配置** (`environment`) | 设定个人默认学科、语言、常用检索策略与写作风格偏好 | 填写学科、默认语言、偏好设置 | 全局自动预填，减少重复输入 |
| **14. 个人中心 / 邀请返利 / 💎会员与算力** | 查看剩余统一 Token、透明模型倍率表、每日免费配额、账单明细、充值或邀请同学返佣 | 购买套餐/Token 包、使用优惠码、查看账单与推广链接 | 统一 Token 余额实时到账、每笔模型折算明细透明可查、邀请佣金返现 |

---

## 十、研究生/博士全生命周期补全（已落地 · 2026-12-11）

> 范围：只做研究生、博士生视角；导师/老师交互类系统功能暂不做。

| 缺口 | 落地形态 | 入口 | 后端 |
| --- | --- | --- | --- |
| 四种论文模式 | 开题/中期、中文硕博大论文、英文 SCI/顶会、中文核心；自动匹配章节骨架、引用格式（GB/T 7714 / IEEE）、目标篇幅；审计按模式检查必填章节、超长篇幅与未清占位符 | 新建论文对话框「论文类型」；「论文写作」顶部「论文模式」切换条 | `GET/PUT /paper/manuscripts/:id/mode`，`ensureSections` 按模式生成章节，Word 导出按 `citation_style` 选格式 |
| 真·投前预审包 | 五人模拟审稿、双盲/去匿名扫描（规则引擎，不耗 Token）、Cover Letter、历史报告 | 新模块「投前预审包」 | `/paper/presubmit/*`，Skill：`review.panel_5`、`gate.double_blind` |
| 盲审修改对照表 | 逐条意见 + 修改说明 + 正文定位，导出 Word 真表格 | 「审稿修回」→「导出盲审修改对照表」 | `GET /paper/rebuttals/blind-table-docx` |
| 科研快修箱 | 免建项目：去 AI 味（含数值/引用零篡改校验 + AI 味评分前后对比）、中英互译、导师/期刊邮件、难论文拆解 | 新模块「科研快修箱」 | `POST /paper/quick-tools/run`，Skill：`write.humanize`、`write.revise`、`paper.deep_read` |
| 高客单包 | 国自然 8 红线审计、专利技术交底书 | 科研快修箱「高阶包」 | Skill：`grant.nsfc_patent` |
| 小论文 → 大论文 | 多篇小论文提炼主线、统一符号表、降自我查重、可选写入绪论 Diff 区 | 「投前预审包」→「小论文 → 毕业大论文」 | `POST /paper/manuscripts/:id/assemble-thesis`，Skill：`thesis.assemble` |
| V1.0 核心 Skill 重写 | `literature.matrix`、`review.write`、`write.chapter`、`write.revise`、`write.humanize`、`gate.evidence`、`rebuttal.respond` 已改 5 段式（角色边界 / 铁律 / 步骤 / 反模式 / 输出契约） | 超管「Agent 与 Skills」 | 迁移 `docs/migrations/20261211_graduate_full_lifecycle.sql` |

**尚待跑通 / 迭代（V1.1）**
- 核心 Skill 正文目前约 350–760 字，距离规划的 1,200–2,500 字还有扩充空间，需要用真实模型逐个跑样例迭代。
- 快修箱与预审包目前在未配置真实模型 Key 时走本地兜底模板；上线前必须用真实模型跑通每个工具。
- 学科差异继续走 `discipline.*` 热插拔 Skill 包，不新增界面。

---

## 十一、引用格式扩展 + 研究范式卡片（已落地 · 2026-12-11）

### 11.1 引用格式（6 种）

| 格式 | 类型 | 文内样式 | 适用 |
|---|---|---|---|
| GB/T 7714-2015 | 顺序编码 | `[1]` | 国内学位论文、中文核心 |
| IEEE | 顺序编码 | `[1]` | 工科、计算机 |
| Vancouver | 顺序编码 | `[1]` | 医学、生命科学 |
| APA 7th | 作者-年份 | `(Vaswani et al., 2017)` | 心理、教育、经管社科 |
| MLA 9th | 作者-年份 | `(Vaswani et al.)` | 人文、语言文学 |
| Chicago（作者-年份） | 作者-年份 | `(Vaswani et al. 2017)` | 历史、社科 |

- 正文写 `[@key]` 占位，**导出 Word 时**按所选格式渲染；顺序制按首次出现编号并合并连号（`[1-3]`），作者-年份制参考文献按字母序且不带序号。
- 参考文献表只列正文实际引用的条目；未在精读矩阵找到的 key 原样保留并在预览里告警，不会静默丢失。
- 接口：`GET /paper/citation/styles`、`PUT /paper/manuscripts/:id/citation-style`、`GET /paper/writing/citations/preview`。前端「论文写作」页新增“引用格式”下拉与“参考文献预览”弹窗。
- **已知限制**：题录里只存了首位作者（`Vaswani, Ashish et al.`），因此多作者条目一律写成“首作者, et al.”，不是各格式要求的完整作者列表；需要完整作者须在精读矩阵补全或后续做 DOI/Crossref 补全。

### 11.2 研究范式卡片（配置驱动）

范式（学科写作习惯）与论文模式（稿件类型）是两个维度：**章节骨架 = 模式章节 + 范式调整**（开题/中期报告例外，范式只改引用与审计）。

| 范式 | 成熟度 | 要点 |
|---|---|---|
| 实证 / 工程型（CS·工科） | beta | 默认骨架，IEEE |
| 临床 / 流行病型（医学） | beta | 去“相关工作”，加“伦理审批”“讨论与局限”，Vancouver；伦理缺失为 blocker |
| 定量社科型 | beta | 重写相关研究/方法/结论，加“机制”，APA |
| 湿实验 / 生命科学型 | experimental | Vancouver |
| 文科论辩型 | experimental | 隐藏“实验方案”“数据与出图”，Chicago |
| 理论 / 数学型 | experimental | 隐藏“实验方案”“数据与出图” |

- 卡片存于表 `paper_research_paradigms`（迁移 `20261211_research_paradigms.sql`），增删范式不用改代码；规则含章节计划、引用默认、隐藏模块、统计工具清单、关键词审计规则、提示词补充。
- 范式联动：章节骨架（套用后统一重新编号）、默认引用格式（仅英文稿件自动切换）、三门禁审计追加范式规则、写作/润色 Prompt 注入范式提示、左侧菜单隐藏不适用模块（当前打开的模块不会被隐藏）。
- 统计工具列表如实标注 `built_in`：目前真正内置的只有 Mean±SD 与 Welch t 检验，卡方 / 生存分析 / ROC / 亚组分析在界面上显示“待支持”。
- **成熟度诚实标注**：没有任何范式标为 `mature`——在用真实模型与样稿验证前，最高只到 `beta`。
- 接口：`GET /paper/paradigms`、`GET/PUT /paper/manuscripts/:id/paradigm`（`apply_skeleton` 控制是否立即套用骨架）。

### 11.3 仍然阻塞 / 待办

1. **真实模型验证（阻塞）**：`paper_llm_model_config` 里的 Anthropic Key 是占位符、OpenAI Key 为空，所有 AI 输出目前仍是本地兜底模板。需要提供有效 Key 后才能迭代主流程 Skill，并据此把范式成熟度升到 `mature`。
2. 内置统计：卡方、ANOVA、回归、生存分析。
3. 完整作者列表（Crossref/DOI 补全）。
4. 选刊推荐 + 投稿截止提醒；查重 / AIGC 检测路线待用户决策。
