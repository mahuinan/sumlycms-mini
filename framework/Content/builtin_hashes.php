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
    '1.0.24' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.25' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.26' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.27' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.28' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.29' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.30' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.31' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.32' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
    '1.0.33' => '362ea9ea6c48301fb90deda6a380d2ae36f6c4a2ef62e8eb579c585d5af28023',
  ),
);
