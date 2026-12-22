<?php
/**
 * 内容资产内置哈希表（构建时生成，勿手改）。
 *
 * 结构：资产 key => [ 版本号 => 该版本随包发布的原样内容哈希 ]。
 * 客户端用它判断本地文件还是不是「原封不动的那份」，
 * 借此区分「用户没改过」和「用户改过」，决定下发时是覆盖还是转人工合入。
 */
return array (
  'rules' => 
  array (
    '1.0.40' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.41' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.42' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.43' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.44' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.45' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.46' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.47' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.48' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.49' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
  ),
);
