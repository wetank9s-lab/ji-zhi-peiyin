<?php

use think\migration\Migrator;

/**
 * S2：协议正文版本管理与用户同意记录。
 *
 * peiyin_legal_doc：每个类型一条草稿 + 多条已发布历史（归档保留）
 * peiyin_consent ：记录用户实际同意的「类型 + 版本」
 */
class PeiyinS2Legal extends Migrator
{
    public function change(): void
    {
        if (!$this->hasTable('peiyin_legal_doc')) {
            $this->table('peiyin_legal_doc', ['comment' => '协议正文版本', 'row_format' => 'DYNAMIC'])
                ->addColumn('doc_type', 'string', ['limit' => 16, 'default' => 'terms', 'comment' => 'terms/privacy'])
                ->addColumn('version', 'integer', ['signed' => false, 'default' => 0, 'comment' => '版本号；0 表示草稿'])
                ->addColumn('title', 'string', ['limit' => 100, 'default' => ''])
                ->addColumn('content', 'text', ['null' => true, 'default' => null, 'comment' => '正文（纯文本/Markdown）'])
                ->addColumn('status', 'string', ['limit' => 16, 'default' => 'draft', 'comment' => 'draft/published/archived'])
                ->addColumn('published_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('published_by', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('operator_name', 'string', ['limit' => 50, 'default' => ''])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['doc_type', 'version'], ['unique' => true, 'name' => 'uk_type_version'])
                ->addIndex(['doc_type', 'status'], ['name' => 'idx_type_status'])
                ->create();
        }

        if (!$this->hasTable('peiyin_consent')) {
            $this->table('peiyin_consent', ['comment' => '用户协议同意记录', 'row_format' => 'DYNAMIC'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('doc_type', 'string', ['limit' => 16, 'default' => 'terms'])
                ->addColumn('version', 'integer', ['signed' => false, 'default' => 0])
                ->addColumn('agreed_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('ip', 'string', ['limit' => 45, 'default' => ''])
                ->addIndex(['user_id', 'doc_type', 'version'], ['unique' => true, 'name' => 'uk_user_type_version'])
                ->create();
        }
    }
}
