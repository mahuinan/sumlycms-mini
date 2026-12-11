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
    '1.0.15' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.16' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.17' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.18' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.19' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.20' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.22' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.23' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.24' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
    '1.0.25' => 'fda8d7f5a3fff107e58c285c97567d7f6b12b767f1afe4597c5a9e55ffcdf6fb',
  ),
);
