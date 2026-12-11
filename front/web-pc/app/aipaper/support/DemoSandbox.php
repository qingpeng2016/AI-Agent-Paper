<?php

declare(strict_types=1);

namespace app\aipaper\support;

/** 沙箱页演示用 CSV：多列、30 行，接近课程实证常见表结构。 */
final class DemoSandbox
{
    public static function csv(): string
    {
        return <<<'CSV'
participant_id,group,age,gender,pre_score,post_score,score
S001,treatment,21,F,62,74,12
S002,treatment,22,M,58,71,13
S003,treatment,20,F,65,78,13
S004,treatment,23,M,60,73,13
S005,treatment,21,F,57,69,12
S006,treatment,22,F,64,80,16
S007,treatment,19,M,55,66,11
S008,treatment,24,M,61,75,14
S009,treatment,20,F,59,72,13
S010,treatment,22,M,63,79,16
S011,treatment,21,F,56,68,12
S012,treatment,23,F,66,81,15
S013,treatment,20,M,54,65,11
S014,treatment,22,M,62,76,14
S015,treatment,21,F,60,74,14
S016,control,22,F,61,64,3
S017,control,21,M,59,62,3
S018,control,23,F,63,66,3
S019,control,20,M,57,60,3
S020,control,22,F,65,68,3
S021,control,21,M,58,61,3
S022,control,24,F,62,65,3
S023,control,19,M,56,59,3
S024,control,22,F,64,67,3
S025,control,23,M,60,63,3
S026,control,21,F,55,58,3
S027,control,20,F,63,66,3
S028,control,22,M,59,62,3
S029,control,21,F,61,64,3
S030,control,23,M,57,60,3
CSV;
    }
}