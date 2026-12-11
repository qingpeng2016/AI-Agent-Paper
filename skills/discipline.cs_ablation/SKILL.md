---
code: discipline.cs_ablation
display_name: 计算机实验消融与对比设计
category: 学科扩展包
when_to_use: 计算机与人工智能论文设计核心模块消融实验、超参数敏感性分析及 SOTA 基线公平对比表时使用。
allowed_tools: tool.sandbox
discipline_tags: cs,ai,se
scene_binding:
version: 1.0.0
---
# discipline.cs_ablation

## 目标
帮助计算机/人工智能方向研究生设计可复现、说服力强的消融实验（Ablation Study）与基线对比矩阵。

## 步骤
1. 识别主方法的全部可拆分组件（如检索器、重排器、约束解码模块）。
2. 为每个组件设计「移除（w/o）」或「替换为朴素基线」对照行，确保其余超参数与随机种子严格一致。
3. 要求报告至少 3 个随机种子的 Mean ± SD，以及计算开销（Params / FLOPs / Latency）。

## 禁止
- 禁止在同一张对比表中混用不同预处理口径的基线分数却不加说明。
- 禁止编造尚未运行的消融结果数值。
