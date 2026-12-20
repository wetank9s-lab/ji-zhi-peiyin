<template>
    <div class="peiyin-console">
        <el-tabs v-model="tab" class="single-section">
            <!-- 工作台 -->
            <el-tab-pane label="概览" name="overview">
                <div class="page--list">
                    <div class="page-head">
                        <div class="page-title">工作台</div>
                        <div class="page-title-desc">
                            数据统计按北京时间；生成任务状态与待处理事项为当前时刻快照。
                        </div>
                    </div>

                    <!-- 日期范围 -->
                    <div class="wb-bar">
                        <el-radio-group v-model="preset" size="default" @change="onPresetChange">
                            <el-radio-button value="today">今日</el-radio-button>
                            <el-radio-button value="yesterday">昨日</el-radio-button>
                            <el-radio-button value="last7">近7天</el-radio-button>
                            <el-radio-button value="last30">近30天</el-radio-button>
                            <el-radio-button value="custom">自定义</el-radio-button>
                        </el-radio-group>
                        <el-date-picker
                            v-if="preset === 'custom'"
                            v-model="customRange"
                            type="daterange"
                            size="default"
                            value-format="YYYY-MM-DD"
                            start-placeholder="开始日期"
                            end-placeholder="结束日期"
                            :disabled-date="disabledDate"
                            range-separator="至"
                            style="width: 260px"
                            @change="onCustomChange"
                        />
                        <span class="wb-updated" v-if="wb.updatedAt">
                            更新于 {{ wb.updatedAt.slice(11) }}
                            <el-button link type="primary" size="small" :loading="wbLoading" @click="loadWorkbench(true)">刷新</el-button>
                        </span>
                        <el-button link type="primary" size="small" @click="helpVisible = true">口径说明</el-button>
                    </div>

                    <!-- 核心指标 -->
                    <el-row :gutter="16" class="wb-cards">
                        <el-col :xs="12" :sm="8" :md="4" v-for="c in coreCards" :key="c.key">
                            <div class="wb-card" :class="{ 'is-link': !!c.path }" @click="c.path && goFiltered(c)">
                                <div class="wb-card-title">{{ c.title }}</div>
                                <div class="wb-card-value" :class="c.tone">{{ c.display }}</div>
                                <div class="wb-card-hint">{{ c.hint }}</div>
                            </div>
                        </el-col>
                    </el-row>

                    <!-- 财务提示 -->
                    <div v-if="wb.canFinance === false" class="wb-note">
                        无财务数据查看权限，支付订单、支付金额与退款金额已隐藏。
                    </div>
                    <div v-else-if="wb.finance && wb.finance.refundFen > 0" class="wb-note">
                        本区间退款 {{ yuan(wb.finance.refundFen) }} 元，已单列，未计入支付金额。
                    </div>

                    <!-- 趋势 -->
                    <div class="panel-card">
                        <div class="card-title-row">
                            <span class="card-title">趋势</span>
                            <el-checkbox-group v-model="trendSeries" size="small" @change="renderTrend">
                                <el-checkbox-button value="newUsers">新增用户</el-checkbox-button>
                                <el-checkbox-button value="voiceUsers">配音用户</el-checkbox-button>
                                <el-checkbox-button value="succeeded">生成成功数</el-checkbox-button>
                                <el-checkbox-button value="paidFen" v-if="wb.canFinance">支付金额</el-checkbox-button>
                            </el-checkbox-group>
                        </div>
                        <div class="wb-trend-wrap">
                            <div ref="trendEl" class="wb-trend"></div>
                            <div v-if="trendEmpty" class="wb-trend-empty">该区间暂无可对比的趋势数据</div>
                        </div>
                    </div>

                    <!-- 生成任务状态 + 待处理事项 -->
                    <el-row :gutter="16">
                        <el-col :md="12" :xs="24">
                            <div class="panel-card wb-panel">
                                <div class="card-title-row">
                                    <span class="card-title">当前任务状态</span>
                                    <el-button link type="primary" size="small" @click="goFiltered({ path: '/admin/peiyin/generationRecord' })">
                                        查看生成记录
                                    </el-button>
                                </div>
                                <div class="wb-status-list">
                                    <div
                                        v-for="s in taskStatusRows"
                                        :key="s.key"
                                        class="wb-status-row"
                                        :class="{ 'is-clickable': s.count !== null }"
                                        @click="s.count !== null && goTaskStatus(s)"
                                    >
                                        <span class="wb-dot" :class="'dot-' + s.key"></span>
                                        <span class="wb-status-name">{{ s.title }}</span>
                                        <span class="wb-status-num">{{ fmt(s.count) }}</span>
                                    </div>
                                </div>
                            </div>
                        </el-col>

                        <el-col :md="12" :xs="24">
                            <div class="panel-card wb-panel">
                                <div class="card-title-row">
                                    <span class="card-title">待处理事项</span>
                                </div>
                                <template v-if="hasPending">
                                    <div v-for="p in pendingRows" :key="p.key" class="wb-pending-row" v-show="p.count > 0">
                                        <div class="wb-pending-main">
                                            <div class="wb-pending-title">{{ p.title }}</div>
                                            <div class="wb-pending-desc">{{ p.desc }}</div>
                                        </div>
                                        <div class="wb-pending-right">
                                            <span class="wb-pending-num">{{ p.count }}</span>
                                            <el-button link type="primary" size="small" @click="goFiltered(p)">查看</el-button>
                                        </div>
                                    </div>
                                </template>
                                <div v-else class="wb-empty">暂无待处理事项</div>
                            </div>
                        </el-col>
                    </el-row>
                </div>

                <el-dialog v-model="helpVisible" title="指标口径" width="620px">
                    <div class="wb-help">
                        <p><b>日期边界</b>：起含终不含，即从开始日 00:00:00 到结束日次日 00:00:00，全部按北京时间。</p>
                        <p><b>新增用户</b>：区间内注册的用户数。</p>
                        <p><b>配音用户</b>：区间内提交过生成任务的去重用户数，同一人多条任务只算一个。</p>
                        <p><b>生成成功</b>：区间内完成成功的任务数，按完成时间归属。</p>
                        <p><b>配音字数</b>：区间内实际结算的字符数，不含预占与失败返还。</p>
                        <p><b>支付订单 / 支付金额</b>：区间内确认支付的订单数与实收金额，按支付时间归属。后台发放、兑换、赠送与补偿不计入。</p>
                        <p><b>退款金额</b>：单独统计，不并入支付金额。支付金额不等于银行卡到账金额（通道手续费未计入）。</p>
                        <p><b>待核查</b>：上游中断或超时、结果不确定的任务，额度已返还，需人工核对。</p>
                        <p><b>日期范围与实时状态</b>：核心指标与趋势随上方日期范围变化；「当前任务状态」与「待处理事项」是当前时刻快照，不受日期范围影响。</p>
                        <p>完整说明见 <code>docs/WORKBENCH-METRICS.md</code>。</p>
                    </div>
                </el-dialog>
            </el-tab-pane>

            <!-- 体验设置 -->
            <el-tab-pane label="体验配置" name="trial">
                <div class="page--settings">
                    <div class="page-head">
                        <div class="page-title">{{ sectionTitle }}</div>
                        <div class="page-title-desc">{{ sectionDesc }}</div>
                    </div>

                    <div class="panel-card">
                        <div class="card-title">注册体验</div>
                        <el-form :model="trial" class="set-form" label-width="110px" @submit.prevent>
                            <el-form-item label="启用体验">
                                <el-switch v-model="trial.enabled" :active-value="1" :inactive-value="0" />
                            </el-form-item>
                            <el-form-item label="体验天数">
                                <el-input-number v-model="trial.days" :min="0" :max="365" />
                            </el-form-item>
                            <el-form-item label="累计字符数">
                                <el-input-number v-model="trial.characters" :min="0" :max="1000000" :step="100" />
                                <div class="block-help">每个用户仅发放一次。</div>
                            </el-form-item>
                            <el-form-item>
                                <div class="form-actions">
                                    <el-button type="primary" :loading="saving" @click="saveTrial">保存</el-button>
                                </div>
                            </el-form-item>
                        </el-form>
                    </div>
                </div>
            </el-tab-pane>

            <!-- 会员套餐 -->
            <el-tab-pane label="正式套餐" name="plan">
                <div class="page--list">
                    <div class="page-head">
                        <div class="page-title">{{ sectionTitle }}</div>
                        <div class="page-title-desc">{{ sectionDesc }}</div>
                    </div>

                    <div class="list-bar">
                        <el-button type="primary" @click="openPlan()">新增套餐</el-button>
                        <span class="bar-hint">在售 {{ planOnSale }} 个 · 草稿与下架 {{ planOff }} 个</span>
                    </div>

                    <el-table :data="plans" border size="small" empty-text="暂无套餐">
                        <el-table-column prop="code" label="标识" width="110" />
                        <el-table-column prop="name" label="名称" min-width="130" />
                        <el-table-column label="售价" width="110">
                            <template #default="{ row }">{{ row.price_yuan }} 元</template>
                        </el-table-column>
                        <el-table-column prop="months" label="月数" width="80" />
                        <el-table-column prop="characters_per_period" label="每月发放" width="120" />
                        <el-table-column prop="sort" label="排序" width="80" />
                        <el-table-column label="订阅" width="80">
                            <template #default="{ row }">{{ row.subscribers }}</template>
                        </el-table-column>
                        <el-table-column label="状态" width="100">
                            <template #default="{ row }">
                                <el-tag :type="row.status === 1 ? 'success' : row.status === 2 ? 'info' : 'warning'">
                                    {{ row.status_text }}
                                </el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column label="操作" width="210" fixed="right">
                            <template #default="{ row }">
                                <el-button link type="primary" @click="openPlan(row)">编辑</el-button>
                                <el-button v-if="row.status !== 1" link type="success" @click="setPlanStatus(row, 1)">上架</el-button>
                                <el-button v-else link type="warning" @click="setPlanStatus(row, 0)">下架</el-button>
                                <el-button v-if="row.can_delete" link type="danger" @click="deletePlan(row)">删除</el-button>
                            </template>
                        </el-table-column>
                    </el-table>

                    <el-dialog v-model="planDialog" :title="planForm.id ? '编辑套餐 #' + planForm.id : '新增套餐'" width="580px" @closed="resetPlan">
                        <el-form :model="planForm" label-width="110px">
                            <el-form-item label="套餐标识">
                                <el-input v-model="planForm.code" disabled :placeholder="planForm.id ? '' : '保存后自动生成，创建后不可修改'" />
                            </el-form-item>
                            <el-form-item label="名称">
                                <el-input v-model="planForm.name" maxlength="50" show-word-limit placeholder="如 月度会员" />
                            </el-form-item>
                            <el-form-item label="售价（元）">
                                <el-input v-model="planForm.price_yuan" placeholder="如 39.00（最多两位小数）" />
                            </el-form-item>
                            <el-form-item label="会员月数">
                                <el-input-number v-model="planForm.months" :min="1" :max="120" />
                            </el-form-item>
                            <el-form-item label="每月发放字符数">
                                <el-input-number v-model="planForm.characters_per_period" :min="1" :max="100000000" :step="1000" />
                                <span class="inline-hint">当期未用完不结转</span>
                            </el-form-item>
                            <el-form-item label="展示说明">
                                <el-input v-model="planForm.description" type="textarea" :rows="2" maxlength="200" show-word-limit placeholder="选填，展示在会员中心" />
                            </el-form-item>
                            <el-form-item label="折扣">
                                <span class="inline-hint">折扣不在套餐里配置，统一到「用户与会员 → 会员活动」设置；这里只维护售价与权益。</span>
                            </el-form-item>
                            <el-form-item label="排序">
                                <el-input-number v-model="planForm.sort" :min="0" :max="999" />
                                <span class="inline-hint">数字小的排前面</span>
                            </el-form-item>
                            <el-form-item label="状态">
                                <el-radio-group v-model="planForm.status">
                                    <el-radio :value="2">草稿</el-radio>
                                    <el-radio :value="1">上架</el-radio>
                                    <el-radio :value="0">下架</el-radio>
                                </el-radio-group>
                            </el-form-item>
                        </el-form>
                        <template #footer>
                            <el-button @click="planDialog = false">取消</el-button>
                            <el-button type="primary" :loading="saving" @click="savePlan">保存</el-button>
                        </template>
                    </el-dialog>
                </div>
            </el-tab-pane>

            <!-- 用户权益（旧入口，保留兼容） -->
            <el-tab-pane label="用户权益" name="user">
                <div class="page--list">
                    <div class="page-head">
                        <div class="page-title">{{ sectionTitle }}</div>
                        <div class="page-title-desc">{{ sectionDesc }}</div>
                    </div>

                    <el-form inline>
                        <el-form-item label="用户ID">
                            <el-input v-model="query.user_id" style="width: 120px" placeholder="如 4" />
                        </el-form-item>
                        <el-form-item label="或手机号">
                            <el-input v-model="query.mobile" style="width: 160px" placeholder="139xxxxxxxx" />
                        </el-form-item>
                        <el-form-item>
                            <el-button type="primary" :loading="loading" @click="doQuery">查询</el-button>
                        </el-form-item>
                    </el-form>

                    <template v-if="detail">
                        <el-descriptions :column="4" border size="small" style="margin-bottom: 16px">
                            <el-descriptions-item label="用户">{{ detail.user.username }}（ID {{ detail.user.id }}）</el-descriptions-item>
                            <el-descriptions-item label="手机号">{{ detail.user.mobile }}</el-descriptions-item>
                            <el-descriptions-item label="可用字符">{{ detail.remaining }}</el-descriptions-item>
                            <el-descriptions-item label="订阅数">{{ detail.subscriptions.length }}</el-descriptions-item>
                        </el-descriptions>

                        <div class="panel-card">
                            <div class="card-title">额度批次</div>
                            <el-table :data="detail.grants" border size="small">
                                <el-table-column prop="source" label="来源" width="90" />
                                <el-table-column prop="characters" label="总额" width="90" />
                                <el-table-column prop="used" label="已用" width="80" />
                                <el-table-column prop="reserved" label="预占" width="80" />
                                <el-table-column prop="remaining" label="剩余" width="90" />
                                <el-table-column prop="starts_at" label="生效" width="170" />
                                <el-table-column prop="expires_at" label="到期" width="170" />
                                <el-table-column label="状态" width="90">
                                    <template #default="{ row }">
                                        <el-tag :type="row.state === '有效' ? 'success' : row.state === '未开始' ? 'warning' : 'info'">{{ row.state }}</el-tag>
                                    </template>
                                </el-table-column>
                                <el-table-column prop="remark" label="备注" min-width="120" />
                            </el-table>
                        </div>

                        <div class="panel-card">
                            <div class="card-title">订阅</div>
                            <el-table :data="detail.subscriptions" border size="small" empty-text="无订阅">
                                <el-table-column prop="id" label="订阅ID" width="90" />
                                <el-table-column prop="plan_id" label="套餐ID" width="90" />
                                <el-table-column prop="anchor_at" label="锚点" width="170" />
                                <el-table-column prop="periods" label="总期数" width="90" />
                                <el-table-column prop="status" label="状态" width="110" />
                            </el-table>
                        </div>

                        <div class="panel-card">
                            <div class="card-title">额度流水（最近 100 条）</div>
                            <el-table :data="detail.ledger" border size="small" empty-text="无流水">
                                <el-table-column prop="id" label="ID" width="80" />
                                <el-table-column prop="task_id" label="任务" width="90" />
                                <el-table-column prop="type" label="类型" width="90" />
                                <el-table-column prop="characters" label="字符" width="90" />
                                <el-table-column prop="balance_after" label="余额" width="90" />
                                <el-table-column prop="created_at" label="时间" width="170" />
                                <el-table-column prop="remark" label="备注" min-width="120" />
                            </el-table>
                        </div>
                    </template>
                </div>
            </el-tab-pane>

            <!-- 发放与补偿（旧入口，保留兼容） -->
            <el-tab-pane label="发放/补偿" name="issue">
                <div class="page--list">
                    <div class="page-head">
                        <div class="page-title">{{ sectionTitle }}</div>
                        <div class="page-title-desc">{{ sectionDesc }}</div>
                    </div>

                    <el-row :gutter="20">
                        <el-col :span="12">
                            <div class="panel-card">
                                <div class="card-title">发放正式会员</div>
                                <el-form :model="issueForm" label-width="90px">
                                    <el-form-item label="用户ID"><el-input v-model="issueForm.user_id" /></el-form-item>
                                    <el-form-item label="套餐">
                                        <el-select v-model="issueForm.plan_id" placeholder="选择套餐" style="width: 100%">
                                            <el-option v-for="p in plans" :key="p.id" :label="`${p.name}（${p.months} 个月）`" :value="p.id" />
                                        </el-select>
                                    </el-form-item>
                                    <el-form-item label="原因"><el-input v-model="issueForm.reason" type="textarea" :rows="2" placeholder="必填" /></el-form-item>
                                    <el-form-item>
                                        <el-button type="primary" :loading="saving" @click="doIssue">确认发放</el-button>
                                    </el-form-item>
                                </el-form>
                            </div>
                        </el-col>
                        <el-col :span="12">
                            <div class="panel-card">
                                <div class="card-title">补偿额度</div>
                                <el-form :model="compForm" label-width="90px">
                                    <el-form-item label="用户ID"><el-input v-model="compForm.user_id" /></el-form-item>
                                    <el-form-item label="字符数"><el-input-number v-model="compForm.characters" :min="1" :step="100" /></el-form-item>
                                    <el-form-item label="有效天数"><el-input-number v-model="compForm.days" :min="1" :max="365" /></el-form-item>
                                    <el-form-item label="原因"><el-input v-model="compForm.reason" type="textarea" :rows="2" placeholder="必填" /></el-form-item>
                                    <el-form-item>
                                        <el-button type="primary" :loading="saving" @click="doCompensate">确认补偿</el-button>
                                    </el-form-item>
                                </el-form>
                            </div>
                        </el-col>
                    </el-row>
                </div>
            </el-tab-pane>

            <!-- 兑换码 -->
            <el-tab-pane label="兑换码" name="redeem">
                <div class="page--list">
                    <div class="page-head">
                        <div class="page-title">{{ sectionTitle }}</div>
                        <div class="page-title-desc">{{ sectionDesc }}</div>
                    </div>

                    <div class="panel-card">
                        <div class="card-title">创建批次</div>
                        <el-form :model="redeemForm" inline>
                            <el-form-item label="名称"><el-input v-model="redeemForm.name" style="width: 150px" /></el-form-item>
                            <el-form-item label="用途">
                                <el-select v-model="redeemForm.purpose" style="width: 120px">
                                    <el-option label="内测" value="internal" />
                                    <el-option label="客服补偿" value="compensation" />
                                    <el-option label="合作推广" value="promo" />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="类型">
                                <el-select v-model="redeemForm.type" style="width: 100px">
                                    <el-option label="体验" value="trial" />
                                    <el-option label="正式" value="plan" />
                                </el-select>
                            </el-form-item>
                            <el-form-item v-if="redeemForm.type === 'trial'" label="天数">
                                <el-input-number v-model="redeemForm.days" :min="1" :max="365" />
                            </el-form-item>
                            <el-form-item v-if="redeemForm.type === 'plan'" label="套餐">
                                <el-select v-model="redeemForm.plan_id" style="width: 140px">
                                    <el-option v-for="p in plans" :key="p.id" :label="p.name" :value="p.id" />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="字符"><el-input-number v-model="redeemForm.characters" :min="0" :step="100" /></el-form-item>
                            <el-form-item label="数量"><el-input-number v-model="redeemForm.quantity" :min="1" :max="5000" /></el-form-item>
                            <el-form-item>
                                <el-button type="primary" :loading="saving" @click="doCreateRedeem">创建并导出</el-button>
                            </el-form-item>
                        </el-form>
                    </div>

                    <el-alert
                        v-if="plainCodes.length"
                        type="success"
                        :closable="false"
                        show-icon
                        style="margin-bottom: 16px"
                        title="兑换码明文（仅此一次显示，请立即复制保存）"
                    >
                        <div class="codes">
                            <code v-for="c in plainCodes" :key="c">{{ c }}</code>
                        </div>
                    </el-alert>

                    <div class="panel-card">
                        <div class="card-title">批次</div>
                        <el-table :data="batches" border size="small">
                            <el-table-column prop="id" label="ID" width="70" />
                            <el-table-column prop="name" label="名称" min-width="120" />
                            <el-table-column prop="purpose" label="用途" width="110" />
                            <el-table-column prop="member_type" label="类型" width="80" />
                            <el-table-column label="已用/总数" width="110">
                                <template #default="{ row }">{{ row.used_count }} / {{ row.total_count }}</template>
                            </el-table-column>
                            <el-table-column prop="characters" label="字符" width="90" />
                            <el-table-column label="状态" width="90">
                                <template #default="{ row }">
                                    <el-tag :type="row.status === 1 ? 'success' : 'info'">{{ row.status === 1 ? '启用' : '停用' }}</el-tag>
                                </template>
                            </el-table-column>
                            <el-table-column prop="created_at" label="创建时间" width="170" />
                            <el-table-column label="操作" width="180" fixed="right">
                                <template #default="{ row }">
                                    <el-button link type="primary" @click="loadRecords(row.id)">兑换记录</el-button>
                                    <el-button v-if="row.status === 1" link type="warning" @click="disableBatch(row)">停用</el-button>
                                </template>
                            </el-table-column>
                        </el-table>
                    </div>

                    <div class="panel-card">
                        <div class="card-title">兑换记录</div>
                        <el-table :data="records" border size="small" empty-text="暂无记录">
                            <el-table-column prop="id" label="ID" width="70" />
                            <el-table-column prop="batch_name" label="批次" min-width="120" />
                            <el-table-column prop="mobile_masked" label="用户" width="130" />
                            <el-table-column prop="grant_id" label="权益批次" width="100" />
                            <el-table-column prop="characters" label="字符" width="90" />
                            <el-table-column prop="created_at" label="兑换时间" width="170" />
                        </el-table>
                    </div>
                </div>
            </el-tab-pane>

            <!-- 协议管理 -->
            <el-tab-pane label="协议管理" name="legal">
                <div class="page--document">
                    <div class="page-head">
                        <div class="page-title">{{ sectionTitle }}</div>
                        <div class="page-title-desc">{{ sectionDesc }}</div>
                    </div>

                    <!-- 协议类型与当前发布状态 -->
                    <div class="panel-card">
                        <div class="legal-top">
                            <el-radio-group v-model="legalType" @change="loadLegal">
                                <el-radio value="terms">用户服务协议</el-radio>
                                <el-radio value="privacy">隐私政策</el-radio>
                            </el-radio-group>
                            <el-tag :type="legalLoginReady ? 'success' : 'info'">
                                {{ legalLoginReady ? '两份均已发布，登录可用' : '登录未开放（协议未全部发布）' }}
                            </el-tag>
                        </div>

                        <el-descriptions :column="3" border size="small" style="margin-top: 16px">
                            <el-descriptions-item label="当前线上版本">
                                {{ legalPublished ? 'v' + legalPublished.version : '已撤下（无线上版本）' }}
                            </el-descriptions-item>
                            <el-descriptions-item label="发布时间">
                                {{ legalPublished?.published_at || '—' }}
                            </el-descriptions-item>
                            <el-descriptions-item label="发布人">
                                {{ legalPublished?.operator_name || '—' }}
                            </el-descriptions-item>
                        </el-descriptions>

                        <div class="legal-actions">
                            <el-button type="warning" plain :disabled="!legalPublished" :loading="saving" @click="withdrawLegal">
                                撤回线上版本
                            </el-button>
                        </div>
                    </div>

                    <!-- 草稿编辑 -->
                    <div class="panel-card">
                        <div class="card-title">草稿正文</div>

                        <div class="doc-body">
                            <el-input
                                v-model="legalDraft.content"
                                class="doc-editor"
                                type="textarea"
                                :rows="16"
                                placeholder="协议正文"
                            />
                        </div>

                        <div class="legal-actions">
                            <el-button :loading="saving" @click="saveLegalDraft">保存草稿</el-button>
                            <el-button @click="previewVisible = true">预览</el-button>
                            <el-button type="primary" :loading="saving" @click="publishLegal">发布为新版本</el-button>
                        </div>
                    </div>

                    <!-- 版本历史 -->
                    <div class="panel-card">
                        <div class="card-title">版本历史</div>
                        <el-table :data="legalHistory" border size="small" empty-text="暂无已发布版本">
                            <el-table-column prop="version" label="版本" width="90">
                                <template #default="{ row }">v{{ row.version }}</template>
                            </el-table-column>
                            <el-table-column prop="status" label="状态" width="120">
                                <template #default="{ row }">
                                    <el-tag :type="row.status === 'published' ? 'success' : row.status === 'withdrawn' ? 'warning' : 'info'">
                                        {{ row.status === 'published' ? '当前线上' : row.status === 'withdrawn' ? '已撤回' : '已归档' }}
                                    </el-tag>
                                </template>
                            </el-table-column>
                            <el-table-column prop="published_at" label="发布时间" width="170" />
                            <el-table-column prop="operator_name" label="发布人" width="130" />
                            <el-table-column label="字数" width="90">
                                <template #default="{ row }">{{ (row.content || '').length }}</template>
                            </el-table-column>
                        </el-table>
                    </div>

                    <el-dialog v-model="previewVisible" title="预览（未发布内容）" width="760px">
                        <pre class="legal-preview">{{ legalDraft.content }}</pre>
                    </el-dialog>
                </div>
            </el-tab-pane>
        </el-tabs>
    </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'

// 一个组件服务多个菜单：按当前路由决定显示哪一段
const route = useRoute()
const router = useRouter()
const SECTION_BY_PATH: Record<string, string> = {
    '/admin/peiyin/dashboard': 'overview',
    '/admin/peiyin/trial': 'trial',
    '/admin/peiyin/plan': 'plan',
    '/admin/peiyin/grants': 'user',
    '/admin/peiyin/grant': 'issue',
    '/admin/peiyin/redeem': 'redeem',
    '/admin/peiyin/legal': 'legal',
}
const sectionTitles: Record<string, string> = {
    overview: '工作台',
    trial: '体验设置',
    plan: '会员套餐',
    user: '用户权益',
    issue: '发放与补偿',
    redeem: '兑换码',
    legal: '协议管理',
}
const sectionDescs: Record<string, string> = {
    overview: '',
    trial: '仅影响新发放权益。',
    plan: '仅影响新发放权益；上架套餐售价须大于 0，免费额度请用「体验设置」。',
    user: '按用户查看额度批次与流水。',
    issue: '每次操作都会记录原因与操作人。',
    redeem: '兑换码明文仅展示一次，请立即保存。',
    legal: '发布后对用户生效。',
}
const section = computed(() => SECTION_BY_PATH[route.path] || 'overview')
const sectionTitle = computed(() => sectionTitles[section.value] || '工作台')
const sectionDesc = computed(() => sectionDescs[section.value] || '')
const tab = ref(section.value)
watch(section, (v) => {
    tab.value = v
    // 从其他菜单回到工作台时重新取一次：页面是同一个组件，不会重新 mount
    if (v === 'overview') {
        nextTick(() => loadWorkbench())
    }
})
const goPath = (path: string) => router.push(path)
const planOnSale = computed(() => plans.value.filter((p: any) => p.status === 1).length)
const planOff = computed(() => plans.value.filter((p: any) => p.status !== 1).length)
const saving = ref(false)
const loading = ref(false)

const trial = reactive({ enabled: 1, days: 3, characters: 1000 })
const plans = ref<any[]>([])
const detail = ref<any>(null)
const query = reactive({ user_id: '', mobile: '' })
const issueForm = reactive({ user_id: '', plan_id: null as any, reason: '' })
const compForm = reactive({ user_id: '', characters: 1000, days: 7, reason: '' })
const redeemForm = reactive({ name: '', purpose: 'internal', type: 'trial', days: 7, plan_id: null as any, characters: 2000, quantity: 5 })
const batches = ref<any[]>([])
const records = ref<any[]>([])
const plainCodes = ref<string[]>([])

const post = (url: string, data: any) => createAxios({ url, method: 'post', data })
const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })

/* ---------------- 运营数据工作台 ---------------- */

const wb = reactive<any>({
    range: null,
    core: {},
    finance: null,
    canFinance: null,
    trend: {},
    taskStatus: {},
    pending: {},
    updatedAt: '',
})
const wbLoading = ref(false)
const preset = ref('today')
const customRange = ref<[string, string] | null>(null)
const helpVisible = ref(false)
const trendSeries = ref<string[]>(['newUsers'])
const trendEl = ref<HTMLElement | null>(null)
let trendChart: any = null

// 指标值：null 表示查询失败 -> 「暂未获取」；0 就是 0，两者不能混
const fmt = (v: any): string => (v === null || v === undefined ? '暂未获取' : String(v))
const yuan = (fen: number | null): string =>
    fen === null || fen === undefined ? '暂未获取' : (fen / 100).toFixed(2)

const coreCards = computed(() => {
    const c = wb.core || {}
    const f = wb.finance || {}
    // carryRange：指标卡是「区间值」，跳转时带当前日期范围，列表条数才与卡片数字对得上
    const cards: any[] = [
        { key: 'newUsers', title: '新增用户', display: fmt(c.newUsers), hint: '区间内注册', tone: '', path: '/admin/user/user', carryRange: true },
        { key: 'voiceUsers', title: '配音用户', display: fmt(c.voiceUsers), hint: '提交过生成任务', tone: '', path: '/admin/peiyin/generationRecord', carryRange: true },
        { key: 'succeeded', title: '生成成功', display: fmt(c.succeeded), hint: '已完成的任务', tone: 'is-good', path: '/admin/peiyin/generationRecord', carryRange: true },
        { key: 'settledChars', title: '配音字数', display: fmt(c.settledChars), hint: '实际结算字符', tone: '', path: '' },
    ]
    // 财务卡片：无权限时给提示而不是编个 0
    if (wb.canFinance === false) {
        cards.push({ key: 'paidOrders', title: '支付订单', display: '无权限', hint: '需财务权限', tone: 'is-muted', path: '' })
        cards.push({ key: 'paidFen', title: '支付金额', display: '无权限', hint: '元', tone: 'is-muted', path: '' })
    } else {
        cards.push({ key: 'paidOrders', title: '支付订单', display: fmt(f.paidOrders), hint: '确认支付', tone: 'is-money', path: '/admin/peiyin/orders', carryRange: true })
        cards.push({ key: 'paidFen', title: '支付金额', display: f.paidFen === null || f.paidFen === undefined ? '暂未获取' : yuan(f.paidFen), hint: '元（未扣手续费）', tone: 'is-money', path: '/admin/peiyin/orders', carryRange: true })
    }
    return cards
})

const taskStatusRows = computed(() => {
    const t = wb.taskStatus || {}
    return [
        { key: 'queued', title: '等待生成', count: t.queued ?? null },
        { key: 'running', title: '正在生成', count: t.running ?? null },
        { key: 'failed', title: '生成失败', count: t.failed ?? null },
        { key: 'uncertain', title: '待核查', count: t.uncertain ?? null },
    ]
})

const pendingRows = computed(() => {
    const p = wb.pending || {}
    return [
        {
            key: 'grantFailed',
            title: '已支付但会员发放失败',
            desc: '需在订单里补发权益',
            count: p.grantFailed ?? null,
            path: '/admin/peiyin/orders',
            query: { grant_status: 'failed' },
        },
        {
            key: 'payUnconfirmed',
            title: '支付结果待确认',
            desc: '下单超 30 分钟仍未支付，渠道可能已扣款',
            count: p.payUnconfirmed ?? null,
            path: '/admin/peiyin/orders',
            query: { status: 'pending' },
        },
        {
            key: 'taskUncertain',
            title: '生成任务待核查',
            desc: '上游中断或超时，结果不确定',
            count: p.taskUncertain ?? null,
            path: '/admin/peiyin/generationRecord',
            query: { status: 'uncertain' },
        },
    ]
})

// 三项都为 0 或都为 null 时不展示列表；只有确实存在异常才逐条显示
const hasPending = computed(() => pendingRows.value.some((p) => (p.count ?? 0) > 0))

const trendEmpty = computed(() => {
    const t = wb.trend || {}
    const keys = trendSeries.value
    if (keys.length === 0) return true
    return keys.every((k) => {
        const arr = t[k]
        return !Array.isArray(arr) || arr.every((p: any) => !p.value)
    })
})

const disabledDate = (d: Date) => d.getTime() > Date.now()

const onPresetChange = () => {
    if (preset.value !== 'custom') {
        loadWorkbench()
    }
}
const onCustomChange = (v: any) => {
    if (v && v[0] && v[1]) {
        loadWorkbench()
    }
}

/**
 * 带筛选跳转到已有列表页：只传目标页已支持的参数，不新增重复明细页。
 *
 * 是否带日期由条目自己声明 `carryRange`，不能按有无 range 一律附加：
 * - 指标卡（新增用户/生成成功等）统计的是区间值，带 range 才与卡片数字对应；
 * - 当前任务状态、待处理事项是**全局当前快照**，与上方统计日期无关。
 *   若也带上 range，会把历史创建、至今仍待核查的记录过滤掉，
 *   导致列表条数少于工作台显示的数字。
 */
const goFiltered = (item: any) => {
    if (!item?.path) return
    const query: Record<string, string> = {}
    if (item.query) Object.assign(query, item.query)
    if (item.carryRange && wb.range?.from) {
        query.from = wb.range.from
        query.to = wb.range.to
    }
    router.push({ path: item.path, query })
}

const goTaskStatus = (s: any) => {
    router.push({ path: '/admin/peiyin/generationRecord', query: { status: s.key } })
}

const loadWorkbench = async (force = false) => {
    wbLoading.value = true
    try {
        const params: any = { preset: preset.value }
        if (preset.value === 'custom') {
            if (!customRange.value?.[0]) {
                ElMessage.warning('请选择自定义日期范围')
                return
            }
            params.from = customRange.value[0]
            params.to = customRange.value[1]
        }
        if (force) params._t = Date.now()
        const res: any = await get('/admin/peiyin.Workbench/index', params)
        const d = res.data || {}
        Object.assign(wb, {
            range: d.range || null,
            core: d.core || {},
            finance: d.finance ?? null,
            canFinance: d.canFinance ?? null,
            trend: d.trend || {},
            taskStatus: d.taskStatus || {},
            pending: d.pending || {},
            updatedAt: d.updatedAt || '',
        })
        // 无财务权限时把支付金额从选中序列里去掉，避免画一条空线
        if (wb.canFinance === false && trendSeries.value.includes('paidFen')) {
            trendSeries.value = trendSeries.value.filter((k) => k !== 'paidFen')
        }
        await nextTick()
        renderTrend()
    } catch (e: any) {
        ElMessage.error(e?.message || '统计数据暂未获取')
    } finally {
        wbLoading.value = false
    }
}

/** 趋势图：单图多序列，不堆叠多张。缺失日期由后端补 0，这里直接画 */
const renderTrend = async () => {
    if (!trendEl.value) return
    const echarts = await import('echarts')
    if (!trendChart) {
        trendChart = echarts.init(trendEl.value)
    }
    const LABELS: Record<string, string> = {
        newUsers: '新增用户',
        voiceUsers: '配音用户',
        succeeded: '生成成功数',
        paidFen: '支付金额（元）',
    }
    const COLORS: Record<string, string> = {
        newUsers: '#409eff',
        voiceUsers: '#67c23a',
        succeeded: '#e6a23c',
        paidFen: '#f56c6c',
    }
    const t = wb.trend || {}
    const dates: string[] = (t.newUsers || t.voiceUsers || t.succeeded || t.paidFen || []).map((p: any) => p.date.slice(5))

    const series = trendSeries.value
        .filter((k) => Array.isArray(t[k]))
        .map((k) => ({
            name: LABELS[k] || k,
            type: 'line',
            smooth: true,
            showSymbol: dates.length <= 31,
            data: (t[k] || []).map((p: any) => (k === 'paidFen' ? Number((p.value / 100).toFixed(2)) : p.value)),
            itemStyle: { color: COLORS[k] },
            lineStyle: { width: 2 },
        }))

    // 全 0 时不画 Y 轴刻度：一条贴底的 0 线配一个「1」的刻度只会让人误以为有数据
    const allZero = series.every((s: any) => s.data.every((v: number) => !v))

    trendChart.setOption(
        {
            grid: { left: 44, right: 20, top: 36, bottom: 28 },
            tooltip: { trigger: 'axis' },
            legend: { show: false },
            xAxis: {
                type: 'category',
                data: dates,
                axisLine: { lineStyle: { color: '#dcdfe6' } },
                axisLabel: { color: '#909399', fontSize: 11 },
            },
            yAxis: {
                type: 'value',
                axisLabel: { show: !allZero, color: '#909399', fontSize: 11 },
                splitLine: { lineStyle: { color: '#f0f2f5' } },
                minInterval: 1,
                max: allZero ? 1 : undefined,
            },
            series: allZero ? [] : series,
        },
        true
    )
    trendChart.resize()
}

const onResize = () => trendChart?.resize()

const loadTrial = async () => {
    const res: any = await get('/admin/peiyin.Trial/index')
    const d = res.data || {}
    // 接口返回布尔，开关按 1/0 判断，这里统一成整型，否则「已启用」会显示成关闭
    Object.assign(trial, { enabled: d.enabled ? 1 : 0, days: d.days, characters: d.characters })
}
const saveTrial = async () => {
    saving.value = true
    try {
        await post('/admin/peiyin.Trial/save', { ...trial })
        ElMessage.success('已保存')
        await loadTrial()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

const loadPlans = async () => {
    const res: any = await get('/admin/peiyin.Plan/index')
    plans.value = res.data.list
}
const planDialog = ref(false)
const planForm = reactive({
    id: 0,
    code: '',
    name: '',
    price_yuan: '',
    months: 1,
    // 不给默认值，避免让人以为"每月 20000 字"是写死的规则
    characters_per_period: undefined as number | undefined,
    description: '',
    promotion_label: '',
    promotion_rate: '1',
    sort: 0,
    status: 2,
})
const resetPlan = () => {
    Object.assign(planForm, {
        id: 0, code: '', name: '', price_yuan: '', months: 1,
        characters_per_period: undefined, description: '', promotion_label: '', promotion_rate: '1', sort: 0, status: 2,
    })
}
const openPlan = async (row?: any) => {
    if (!row) {
        resetPlan()
        planDialog.value = true
        return
    }
    try {
        const res: any = await get('/admin/peiyin.Plan/read', { id: row.id })
        const d = res.data
        Object.assign(planForm, {
            id: d.id,
            code: d.code,
            name: d.name,
            price_yuan: d.price_yuan,
            months: d.months,
            characters_per_period: d.characters_per_period,
            description: d.description || '',
            promotion_label: d.promotion_label || '',
            promotion_rate: String(d.promotion_rate ?? '1'),
            sort: d.sort,
            status: d.status,
        })
        planDialog.value = true
    } catch (e: any) {
        ElMessage.error(e?.message || '读取套餐失败')
    }
}
const savePlan = async () => {
    saving.value = true
    try {
        await post('/admin/peiyin.Plan/save', { ...planForm })
        ElMessage.success('已保存')
        planDialog.value = false
        await loadPlans()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}
const setPlanStatus = async (row: any, status: number) => {
    try {
        await post('/admin/peiyin.Plan/status', { id: row.id, status })
        ElMessage.success('已更新')
        await loadPlans()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    }
}
const deletePlan = async (row: any) => {
    try {
        await ElMessageBox.confirm('仅草稿且无订阅/发放记录可删除，确认删除？', '确认删除', { type: 'warning' })
    } catch {
        return
    }
    try {
        await post('/admin/peiyin.Plan/delete', { id: row.id })
        ElMessage.success('已删除')
        await loadPlans()
    } catch (e: any) {
        ElMessage.error(e?.message || '删除失败')
    }
}

const doQuery = async () => {
    loading.value = true
    try {
        const res: any = await get('/admin/peiyin.Grant/query', { user_id: query.user_id || 0, mobile: query.mobile || '' })
        detail.value = res.data
    } catch (e: any) {
        detail.value = null
        ElMessage.error(e?.message || '查询失败')
    } finally {
        loading.value = false
    }
}

const doIssue = async () => {
    saving.value = true
    try {
        await post('/admin/peiyin.Grant/issue', { ...issueForm })
        ElMessage.success('已发放')
        issueForm.reason = ''
    } catch (e: any) {
        ElMessage.error(e?.message || '发放失败')
    } finally {
        saving.value = false
    }
}
const doCompensate = async () => {
    saving.value = true
    try {
        await post('/admin/peiyin.Grant/compensate', { ...compForm })
        ElMessage.success('已补偿')
        compForm.reason = ''
    } catch (e: any) {
        ElMessage.error(e?.message || '补偿失败')
    } finally {
        saving.value = false
    }
}

const loadBatches = async () => {
    const res: any = await get('/admin/peiyin.Redeem/index')
    batches.value = res.data.list
}
const doCreateRedeem = async () => {
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.Redeem/create', { ...redeemForm })
        plainCodes.value = res.data.codes || []
        ElMessage.success('已创建批次 ' + res.data.batch_id)
        await loadBatches()
    } catch (e: any) {
        ElMessage.error(e?.message || '创建失败')
    } finally {
        saving.value = false
    }
}
const disableBatch = async (row: any) => {
    try {
        await ElMessageBox.confirm('停用后该批次剩余兑换码不可再兑换，历史记录保留。', '确认停用', { type: 'warning' })
    } catch {
        return
    }
    try {
        await post('/admin/peiyin.Redeem/disable', { id: row.id })
        ElMessage.success('已停用')
        await loadBatches()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    }
}
const loadRecords = async (batchId: number) => {
    const res: any = await get('/admin/peiyin.Redeem/records', { batch_id: batchId })
    records.value = res.data.list
}

const legalType = ref('terms')
const legalDraft = reactive({ content: '', title: '' })
const legalPublished = ref<any>(null)
const legalHistory = ref<any[]>([])
const legalLoginReady = ref(false)
const previewVisible = ref(false)

const loadLegal = async () => {
    try {
        const res: any = await get('/admin/peiyin.Legal/index', { type: legalType.value })
        const d = res.data
        legalDraft.content = d.draft?.content || ''
        legalDraft.title = d.draft?.title || ''
        legalPublished.value = d.published
        legalHistory.value = d.history || []
        legalLoginReady.value = !!d.loginReady
    } catch (e: any) {
        ElMessage.error(e?.message || '读取协议失败')
    }
}
const saveLegalDraft = async () => {
    saving.value = true
    try {
        await post('/admin/peiyin.Legal/saveDraft', { type: legalType.value, content: legalDraft.content, title: legalDraft.title })
        ElMessage.success('草稿已保存')
        await loadLegal()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}
const withdrawLegal = async () => {
    let reason = ''
    try {
        const r: any = await ElMessageBox.prompt('撤回后将暂停新用户登录。请填写撤回原因。', '撤回线上版本', {
            type: 'warning',
            confirmButtonText: '确认撤回',
            cancelButtonText: '取消',
            inputPlaceholder: '撤回原因',
            inputValidator: (v: string) => (v && v.trim().length >= 4 ? true : '原因至少 4 个字'),
        })
        reason = (r?.value || '').trim()
    } catch {
        return
    }
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.Legal/withdraw', { type: legalType.value, reason })
        ElMessage.success(res.msg || '已撤回')
        await loadLegal()
    } catch (e: any) {
        ElMessage.error(e?.message || '撤回失败')
    } finally {
        saving.value = false
    }
}

// 发布用编辑器里的当前内容：服务端在同一事务里保存草稿并生成新版本
const publishLegal = async () => {
    if (!legalDraft.content.trim()) {
        ElMessage.error('协议正文不能为空')
        return
    }
    try {
        await ElMessageBox.confirm('发布后将对用户生效，确认发布？', '确认发布', { type: 'warning' })
    } catch {
        return
    }
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.Legal/publish', {
            type: legalType.value,
            content: legalDraft.content,
            title: legalDraft.title,
        })
        ElMessage.success(res.msg || '已发布')
        await loadLegal()
    } catch (e: any) {
        ElMessage.error(e?.message || '发布失败')
    } finally {
        saving.value = false
    }
}

onMounted(async () => {
    await loadTrial()
    await loadPlans()
    await loadBatches()
    await loadLegal()
    // 工作台放最后：页面是同一组件的多个标签页，切到概览时才有图表容器
    if (section.value === 'overview') {
        await loadWorkbench()
    }
    window.addEventListener('resize', onResize)
})

onUnmounted(() => {
    window.removeEventListener('resize', onResize)
    trendChart?.dispose()
    trendChart = null
})
</script>

<style scoped>
.peiyin-console {
    padding: 0;
}
.codes {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 6px;
}
.codes code {
    background: var(--el-fill-color-light);
    padding: 2px 8px;
    border-radius: 4px;
    font-family: monospace;
}
.ov-card {
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 10px;
    padding: 16px;
    margin-bottom: 20px;
    min-width: 0;
}
.ov-title {
    font-size: 14px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}
.ov-value {
    font-size: 20px;
    font-weight: 600;
    margin: 6px 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.ov-desc {
    font-size: 13px;
    color: var(--el-text-color-secondary);
    margin-bottom: 8px;
}

/* ---------------- 运营数据工作台 ---------------- */
.wb-bar {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 16px;
}
.wb-updated {
    margin-left: auto;
    font-size: 12px;
    color: var(--el-text-color-secondary);
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.wb-cards {
    margin-bottom: 4px;
}
.wb-card {
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 10px;
    padding: 14px 16px;
    margin-bottom: 16px;
    min-width: 0;
    transition: border-color 0.15s;
}
.wb-card.is-link {
    cursor: pointer;
}
.wb-card.is-link:hover {
    border-color: var(--el-color-primary-light-5);
}
.wb-card-title {
    font-size: 13px;
    color: var(--el-text-color-secondary);
}
.wb-card-value {
    font-size: 24px;
    font-weight: 600;
    line-height: 32px;
    margin: 4px 0 2px;
    color: var(--el-text-color-primary);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.wb-card-value.is-good {
    color: var(--el-color-success);
}
.wb-card-value.is-money {
    color: var(--el-color-danger);
}
.wb-card-value.is-muted {
    color: var(--el-text-color-placeholder);
    font-size: 16px;
    line-height: 32px;
}
.wb-card-hint {
    font-size: 12px;
    color: var(--el-text-color-placeholder);
}
.wb-note {
    font-size: 13px;
    color: var(--el-text-color-secondary);
    background: var(--el-fill-color-lighter);
    border-radius: 6px;
    padding: 8px 12px;
    margin-bottom: 16px;
}
.card-title-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}
.card-title-row .card-title {
    margin-bottom: 0;
}
.wb-trend-wrap {
    position: relative;
}
.wb-trend {
    width: 100%;
    height: 220px;
}
/* 空状态叠在图表正中，不占额外高度也不压住坐标轴 */
.wb-trend-empty {
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    font-size: 13px;
    color: var(--el-text-color-placeholder);
    background: var(--el-bg-color);
    padding: 6px 14px;
    border-radius: 14px;
    pointer-events: none;
}
.wb-panel {
    height: calc(100% - 20px);
}
.wb-status-list {
    display: flex;
    flex-direction: column;
}
.wb-status-row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 0;
    border-bottom: 1px dashed var(--el-border-color-lighter);
}
.wb-status-row:last-child {
    border-bottom: none;
}
.wb-status-row.is-clickable {
    cursor: pointer;
}
.wb-status-row.is-clickable:hover .wb-status-name {
    color: var(--el-color-primary);
}
.wb-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    flex: none;
    background: var(--el-color-info);
}
.dot-queued { background: #909399; }
.dot-running { background: #409eff; }
.dot-failed { background: #f56c6c; }
.dot-uncertain { background: #e6a23c; }
.wb-status-name {
    font-size: 13px;
    color: var(--el-text-color-regular);
}
.wb-status-num {
    margin-left: auto;
    font-size: 15px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}
.wb-pending-row {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 10px 0;
    border-bottom: 1px dashed var(--el-border-color-lighter);
}
.wb-pending-row:last-child {
    border-bottom: none;
}
.wb-pending-main {
    min-width: 0;
    flex: 1;
}
.wb-pending-title {
    font-size: 13px;
    color: var(--el-text-color-primary);
}
.wb-pending-desc {
    font-size: 12px;
    color: var(--el-text-color-placeholder);
    margin-top: 2px;
}
.wb-pending-right {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex: none;
}
.wb-pending-num {
    font-size: 15px;
    font-weight: 600;
    color: var(--el-color-warning);
}
.wb-empty {
    font-size: 13px;
    color: var(--el-text-color-placeholder);
    text-align: center;
    padding: 24px 0;
}
.wb-help p {
    font-size: 13px;
    line-height: 22px;
    margin: 0 0 8px;
    color: var(--el-text-color-regular);
}
.wb-help code {
    background: var(--el-fill-color-light);
    padding: 1px 6px;
    border-radius: 4px;
}
.single-section :deep(.el-tabs__header) {
    display: none;
}
.list-bar {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
}
.bar-hint {
    color: var(--el-text-color-secondary);
    font-size: 13px;
}
.inline-hint {
    margin-left: 8px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
}
.legal-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
}
.legal-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 16px;
    flex-wrap: wrap;
}
.legal-preview {
    white-space: pre-wrap;
    word-break: break-word;
    max-height: 460px;
    overflow: auto;
    font-family: inherit;
    font-size: 14px;
    line-height: 24px;
    margin: 0;
}
</style>
