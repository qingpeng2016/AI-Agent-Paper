-- Repair double-UTF-8 in requirement snapshot display names (e.g. GB/T 毕设 shown as GB/T æ¯•è®¾).
USE aipaper;

UPDATE mvp_requirement_snapshots
SET name_zh = CONVERT(CAST(CONVERT(name_zh USING latin1) AS BINARY) USING utf8mb4)
WHERE HEX(name_zh) = '47422F5420C3A6C2AFE280A2C3A8C2AEC2BE';