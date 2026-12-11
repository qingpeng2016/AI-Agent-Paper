---
name: literature_search
description: V1 学生工作台步骤。运行时由 MockEngine 返回结构化结果，不调用模型。
---

# literature_search

## 何时使用
学生在对应页面点击生成，或向导进入该步。

## 读取
当前稿件、已锁定文献版本、超管已发布快照。

## 写回
见 `docs/文档/mvp版本/技术实现.md` 中该 step_key 的落库表。

## 禁止
本文件不被运行时加载。`app/aipaper/service/MockEngine.php` 按同名步骤直接返回。
