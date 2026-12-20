<template>
    <div class="page--list">
        <div class="page-head">
            <div class="page-title">邀请礼包</div>
            <div class="page-title-desc">
                每成功邀请 1 位新用户，得一份「X 天 + XX 字符」体验礼包（任一用尽即结束）。
                配置每次保存生成新版本，已建立的邀请一律按当时快照结算，改配置不追溯历史。
            </div>
        </div>

        <!-- 活动总开关状态：运营第一眼要看的信息 -->
        <el-alert :type="statusAlert.type" :closable="false" class="status-bar" show-icon>
            <template #title>
                <b>{{ statusAlert.title }}</b>
                <span class="status-sub">{{ statusAlert.desc }}</span>
            </template>
        </el-alert>

        <el-tabs v-model="tab" class="invite-tabs">
            <!-- ================= 活动设置 ================= -->
            <el-tab-pane label="活动设置" name="config">
                <!-- 独立活动总开关：与配置版本解耦，唯一能改变活动对外状态的入口 -->
                <div class="switch-panel">
                    <div class="switch-head">
                        <span class="switch-label">活动状态</span>
                        <el-tag :type="activityTagType" size="large">{{ activityLabel }}</el-tag>
                        <span class="switch-reason">{{ activityReason }}</span>
                    </div>
                    <div class="switch-actions">
                        <el-button
                            v-if="activity.status !== 'open'"
                            type="success"
                            :disabled="!activity.precheck?.ok"
                            :loading="switching"
                            @click="openActivityDialog"
                        >开启活动</el-button>
                        <el-button
                            v-if="activity.status === 'open'"
                            type="warning"
                            :loading="switching"
                            @click="changeActivity('paused')"
                        >暂停活动</el-button>
                        <el-button
                            v-if="activity.status === 'open' || activity.status === 'paused'"
                            type="danger"
                            plain
                            :loading="switching"
                            @click="changeActivity('closed')"
                        >关闭活动</el-button>
                    </div>
                    <div v-if="activity.precheck && !activity.precheck.ok" class="switch-block-hint">
                        当前无法开启：{{ activity.precheck.msg }}
                    </div>
                    <div class="switch-hint">
                        保存设置只改奖励与文案，<b>不会开启活动</b>；开启/暂停/关闭是独立操作，需二次确认并填写原因。
                    </div>
                </div>

                <el-form v-if="cfg" label-width="150px" class="cfg-form">
                    <el-divider content-position="left">活动时间</el-divider>
                    <el-form-item label="活动时间">
                        <el-date-picker v-model="cfg.startsAt" type="datetime" value-format="YYYY-MM-DD HH:mm:ss"
                            placeholder="开始（留空=立即）" style="width: 210px" />
                        <span class="sep">→</span>
                        <el-date-picker v-model="cfg.endsAt" type="datetime" value-format="YYYY-MM-DD HH:mm:ss"
                            placeholder="结束（留空=手动结束）" style="width: 210px" />
                    </el-form-item>
                    <el-form-item label="投放渠道">
                        <el-checkbox v-model="cfg.channelPc">PC 网页</el-checkbox>
                        <el-checkbox v-model="cfg.channelH5">H5 / 手机浏览器</el-checkbox>
                        <el-checkbox v-model="cfg.channelMp">微信 / 小程序</el-checkbox>
                        <div v-if="cfg.channelMp" class="warn-inline">
                            微信渠道的有奖分享需先通过平台规则审查，未经审查请勿开启。
                        </div>
                    </el-form-item>

                    <el-divider content-position="left">礼包参数</el-divider>
                    <el-form-item label="礼包使用天数">
                        <el-input-number v-model="cfg.rewardDays" :min="1" :max="365" />
                        <span class="hint">首次使用后开始计算，天数到即结束。</span>
                    </el-form-item>
                    <el-form-item label="礼包字符数">
                        <el-input-number v-model="cfg.rewardCharacters" :min="1" :max="100000" :step="100" />
                        <span class="hint">礼包唯一可消耗额度，字符用完即结束。</span>
                    </el-form-item>
                    <el-form-item label="待启用保留期限">
                        <el-input-number v-model="cfg.packageKeepDays" :min="1" :max="365" />
                        <span class="hint">天。领取后此期限内不使用则礼包自动失效，默认 30。</span>
                    </el-form-item>

                    <el-divider content-position="left">限额与归因</el-divider>
                    <el-form-item label="每日奖励上限">
                        <el-input-number v-model="cfg.dailyLimit" :min="0" :max="100" />
                        <span class="hint">每位邀请人每日最多计几人，0 = 不限。</span>
                    </el-form-item>
                    <el-form-item label="每月奖励上限">
                        <el-input-number v-model="cfg.monthlyLimit" :min="0" :max="1000" />
                        <span class="hint">每位邀请人每月最多计几人，0 = 不限。</span>
                    </el-form-item>
                    <el-form-item label="归属有效期">
                        <el-input-number v-model="cfg.attrTtlDays" :min="1" :max="90" />
                        <span class="hint">天，默认 7。用户首次点击邀请链接起算，超期不再归属。</span>
                    </el-form-item>

                    <el-divider content-position="left">风控</el-divider>
                    <el-form-item label="低风险自动放行">
                        <el-switch v-model="cfg.riskAutoApproveBool" />
                        <span class="hint">关闭后所有奖励都需人工审核。</span>
                    </el-form-item>
                    <el-form-item label="人工审核门槛">
                        <el-select v-model="cfg.riskManualLevel" style="width: 200px">
                            <el-option label="低风险以上都要审核" value="low" />
                            <el-option label="中风险以上都要审核（推荐）" value="medium" />
                            <el-option label="仅高风险要审核" value="high" />
                        </el-select>
                        <div class="hint">低于门槛的自动放行。任何情况下都不会仅凭相同 IP 判定作弊。</div>
                    </el-form-item>

                    <el-divider content-position="left">页面文案</el-divider>
                    <el-form-item label="活动标题">
                        <el-input v-model="cfg.title" maxlength="60" show-word-limit />
                    </el-form-item>
                    <el-form-item label="活动副标题">
                        <el-input v-model="cfg.subtitle" maxlength="120" show-word-limit />
                    </el-form-item>
                    <el-form-item label="分享描述">
                        <el-input v-model="cfg.shareDesc" maxlength="120" show-word-limit />
                    </el-form-item>
                    <el-form-item label="活动规则">
                        <el-input v-model="cfg.rules" type="textarea" :rows="7" />
                    </el-form-item>

                    <el-form-item>
                        <el-button type="primary" :loading="saving" @click="saveConfig">保存设置</el-button>
                        <el-button @click="loadConfig">重置</el-button>
                        <span class="hint">保存后版本号 +1，历史版本与已结算单据不受影响，活动开关不变。</span>
                    </el-form-item>
                </el-form>

                <!-- 高级记录：版本历史 + 启停审计，默认折叠，普通运营不必关注 -->
                <el-collapse class="advanced-log">
                    <el-collapse-item title="高级记录（版本历史 / 启停审计）" name="log">
                        <el-divider content-position="left">版本历史</el-divider>
                        <el-table :data="history" border size="small" empty-text="暂无版本">
                            <el-table-column label="版本" width="110">
                                <template #default="{ row }">
                                    <b>v{{ row.version }}</b>
                                    <el-tag v-if="row.isCurrent" type="success" size="small" class="ml6">当前</el-tag>
                                </template>
                            </el-table-column>
                            <el-table-column label="礼包" min-width="220">
                                <template #default="{ row }">
                                    {{ row.rewardDays }} 天 + {{ row.rewardCharacters }} 字符
                                    <span class="muted">（保留 {{ row.packageKeepDays ?? 30 }} 天）</span>
                                </template>
                            </el-table-column>
                            <el-table-column label="限额" width="130">
                                <template #default="{ row }">
                                    日 {{ row.dailyLimit || '不限' }} / 月 {{ row.monthlyLimit || '不限' }}
                                </template>
                            </el-table-column>
                            <el-table-column label="已引用" width="90">
                                <template #default="{ row }">
                                    <span :class="{ 'warn-text': row.usedByRewards > 0 }">{{ row.usedByRewards }} 单</span>
                                </template>
                            </el-table-column>
                            <el-table-column label="创建时间" width="150">
                                <template #default="{ row }">{{ fmt(row.createdAt) }}</template>
                            </el-table-column>
                        </el-table>

                        <el-divider content-position="left">启停审计</el-divider>
                        <el-table :data="activityLogs" border size="small" empty-text="暂无审计记录">
                            <el-table-column label="操作" width="90">
                                <template #default="{ row }">
                                    <el-tag :type="logTagType(row.to_status)" size="small">{{ logLabel(row.to_status) }}</el-tag>
                                </template>
                            </el-table-column>
                            <el-table-column label="变更" width="150">
                                <template #default="{ row }">{{ logLabel(row.from_status) }} → {{ logLabel(row.to_status) }}</template>
                            </el-table-column>
                            <el-table-column prop="operator_name" label="操作人" width="120" />
                            <el-table-column prop="reason" label="原因" min-width="200" />
                            <el-table-column label="时间" width="150">
                                <template #default="{ row }">{{ fmt(row.created_at) }}</template>
                            </el-table-column>
                        </el-table>
                    </el-collapse-item>
                </el-collapse>
            </el-tab-pane>

            <!-- ================= 邀请与奖励 ================= -->
            <el-tab-pane label="邀请与奖励" name="records">
                <el-divider content-position="left">邀请记录</el-divider>
                <div class="list-bar">
                    <el-input v-model="attrFilter.keyword" placeholder="邀请码 / 手机号后几位" clearable style="width: 220px" />
                    <el-select v-model="attrFilter.status" placeholder="全部状态" clearable style="width: 140px">
                        <el-option v-for="(label, k) in ATTR_STATUS" :key="k" :label="label" :value="k" />
                    </el-select>
                    <el-button type="primary" @click="loadAttrs(1)">查询</el-button>
                    <span class="bar-hint">共 {{ attrTotal }} 条</span>
                </div>
                <el-table :data="attrs" border size="small" empty-text="暂无邀请记录">
                    <el-table-column prop="id" label="ID" width="70" />
                    <el-table-column label="邀请人" min-width="130">
                        <template #default="{ row }">{{ row.inviterPhone || '—' }}</template>
                    </el-table-column>
                    <el-table-column label="被邀请人" min-width="130">
                        <template #default="{ row }">{{ row.inviteePhone || '（未注册）' }}</template>
                    </el-table-column>
                    <el-table-column prop="code" label="邀请码" width="110" />
                    <el-table-column prop="channel" label="渠道" width="80" />
                    <el-table-column label="归因状态" width="90">
                        <template #default="{ row }">
                            <el-tag :type="attrTagType(row.status)" size="small">{{ row.statusLabel }}</el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column label="奖励状态" width="100">
                        <template #default="{ row }">
                            <span v-if="row.rewardStatus" :class="rewardClass(row.rewardStatus)">{{ row.rewardStatusLabel }}</span>
                            <span v-else class="muted">—</span>
                        </template>
                    </el-table-column>
                    <el-table-column label="风控" width="90">
                        <template #default="{ row }">
                            <span v-if="row.riskLabel" :class="riskClass(row.riskLevel)">{{ row.riskLabel }}</span>
                            <span v-else class="muted">—</span>
                        </template>
                    </el-table-column>
                    <el-table-column label="绑定时间" width="150">
                        <template #default="{ row }">{{ fmt(row.boundAt) }}</template>
                    </el-table-column>
                    <el-table-column label="创建时间" width="150">
                        <template #default="{ row }">{{ fmt(row.createdAt) }}</template>
                    </el-table-column>
                </el-table>
                <el-pagination
                    class="pager"
                    layout="total, prev, pager, next"
                    :total="attrTotal"
                    :page-size="attrFilter.size"
                    :current-page="attrFilter.page"
                    @current-change="loadAttrs"
                />

                <el-divider content-position="left">奖励流水</el-divider>
                <div class="list-bar">
                    <el-input v-model="rewardFilter.keyword" placeholder="邀请人手机号后几位" clearable style="width: 200px" />
                    <el-select v-model="rewardFilter.status" placeholder="全部审核状态" clearable style="width: 130px">
                        <el-option v-for="(label, k) in REWARD_STATUS" :key="k" :label="label" :value="k" />
                    </el-select>
                    <el-select v-model="rewardFilter.risk_level" placeholder="全部风控" clearable style="width: 120px">
                        <el-option v-for="(label, k) in RISK_LEVEL" :key="k" :label="label" :value="k" />
                    </el-select>
                    <el-button type="primary" @click="loadRewards(1)">查询</el-button>
                    <span class="bar-hint">共 {{ rewardTotal }} 条</span>
                </div>
                <el-table :data="rewards" border size="small" empty-text="暂无奖励流水">
                    <el-table-column prop="id" label="ID" width="70" />
                    <el-table-column label="邀请人" min-width="120">
                        <template #default="{ row }">{{ row.inviterPhone || '—' }}</template>
                    </el-table-column>
                    <el-table-column label="礼包内容" min-width="180">
                        <template #default="{ row }">
                            <b>{{ row.packageDays }} 天 + {{ row.packageCharacters }} 字符</b>
                            <div class="sub-line">已用 {{ row.packageUsed ?? 0 }} / 剩余 {{ row.packageRemaining ?? row.packageCharacters }} 字</div>
                        </template>
                    </el-table-column>
                    <el-table-column label="礼包状态" width="100">
                        <template #default="{ row }">
                            <el-tag v-if="row.packageState" :type="packageTagType(row.packageState)" size="small">
                                {{ row.packageStateLabel }}
                            </el-tag>
                            <span v-else class="muted">—</span>
                        </template>
                    </el-table-column>
                    <el-table-column label="使用区间" min-width="180">
                        <template #default="{ row }">
                            <template v-if="row.packageStartsAt">
                                {{ fmt(row.packageStartsAt) }} → {{ fmt(row.packageEndsAt) }}
                            </template>
                            <span v-else class="muted">待启用（未开始计时）</span>
                        </template>
                    </el-table-column>
                    <el-table-column label="审核状态" width="100">
                        <template #default="{ row }">
                            <el-tag :type="rewardTagType(row.status)" size="small">{{ row.statusLabel }}</el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column label="风控" min-width="150">
                        <template #default="{ row }">
                            <span :class="riskClass(row.riskLevel)">{{ row.riskLabel || '—' }}</span>
                            <div v-if="row.riskReasons" class="sub-line">{{ row.riskReasons }}</div>
                        </template>
                    </el-table-column>
                    <el-table-column label="审核" min-width="140">
                        <template #default="{ row }">
                            <span v-if="row.reviewReason">{{ row.reviewReason }}</span>
                            <span v-else class="muted">—</span>
                            <div v-if="row.reviewedAt" class="sub-line">{{ fmt(row.reviewedAt) }}</div>
                        </template>
                    </el-table-column>
                    <el-table-column label="操作" width="150" fixed="right">
                        <template #default="{ row }">
                            <el-button
                                v-if="row.status === 'pending' || row.status === 'failed'"
                                link type="primary" @click="openReview(row)"
                            >审核</el-button>
                            <el-button
                                v-if="row.status === 'granted'"
                                link type="danger" @click="openRevoke(row)"
                            >冲正</el-button>
                            <span v-if="row.error" class="err-hint" :title="row.error">发放失败</span>
                        </template>
                    </el-table-column>
                </el-table>
                <el-pagination
                    class="pager"
                    layout="total, prev, pager, next"
                    :total="rewardTotal"
                    :page-size="rewardFilter.size"
                    :current-page="rewardFilter.page"
                    @current-change="loadRewards"
                />
            </el-tab-pane>

            <!-- ================= 活动数据 ================= -->
            <el-tab-pane label="活动数据" name="stats">
                <div class="list-bar">
                    <span class="bar-label">统计区间</span>
                    <el-date-picker v-model="range.from" type="date" value-format="YYYY-MM-DD" placeholder="开始" style="width: 150px" />
                    <span class="sep">→</span>
                    <el-date-picker v-model="range.to" type="date" value-format="YYYY-MM-DD" placeholder="结束" style="width: 150px" />
                    <el-button type="primary" @click="loadStats">统计</el-button>
                    <el-button @click="clearRange">全部时间</el-button>
                </div>

                <el-alert v-if="statsIsEmpty" type="info" :closable="false" class="tip"
                    title="当前区间内没有任何真实邀请数据。此处不生成模拟数字，投入运营后再回来查看。" />

                <div class="stat-grid">
                    <div class="stat-card">
                        <div class="stat-label">绑定成功</div>
                        <div class="stat-value">{{ stats.attr?.bound ?? 0 }}</div>
                        <div class="stat-foot">归因总数 {{ stats.attr?.total ?? 0 }}，转化 {{ stats.attr?.boundRate ?? 0 }}%</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label">已发礼包</div>
                        <div class="stat-value">{{ stats.reward?.grantedCount ?? 0 }}</div>
                        <div class="stat-foot">待审核 {{ stats.reward?.pendingReview ?? 0 }} 单</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label">累计礼包天数</div>
                        <div class="stat-value c-days">{{ stats.reward?.totalDays ?? 0 }}</div>
                        <div class="stat-foot">今日 +{{ stats.today?.days ?? 0 }} 天</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label">累计礼包字符</div>
                        <div class="stat-value c-chars">{{ stats.reward?.totalChars ?? 0 }}</div>
                        <div class="stat-foot">今日 +{{ stats.today?.chars ?? 0 }}</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label">参与邀请人数</div>
                        <div class="stat-value">{{ stats.uniqueInviters ?? 0 }}</div>
                        <div class="stat-foot">今日新增归因 {{ stats.today?.invites ?? 0 }}</div>
                    </div>
                </div>

                <el-row :gutter="16" class="mt12">
                    <el-col :span="12">
                        <div class="panel">
                            <div class="panel-title">近 14 天趋势</div>
                            <table class="mini-table">
                                <thead><tr><th>日期</th><th>归因</th><th>发放</th><th>礼包天数</th></tr></thead>
                                <tbody>
                                    <tr v-for="t in stats.trend || []" :key="t.date">
                                        <td>{{ t.date.slice(5) }}</td>
                                        <td>{{ t.invites }}</td>
                                        <td>{{ t.granted }}</td>
                                        <td>{{ t.days }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </el-col>
                    <el-col :span="12">
                        <div class="panel">
                            <div class="panel-title">邀请人排行（已发放）</div>
                            <table class="mini-table" v-if="(stats.top || []).length">
                                <thead><tr><th>邀请人</th><th>人数</th><th>天数</th><th>字符</th></tr></thead>
                                <tbody>
                                    <tr v-for="t in stats.top" :key="t.inviterId">
                                        <td>{{ t.inviterPhone }}</td>
                                        <td>{{ t.count }}</td>
                                        <td>{{ t.days }}</td>
                                        <td>{{ t.chars }}</td>
                                    </tr>
                                </tbody>
                            </table>
                            <div v-else class="muted pad12">暂无数据</div>
                        </div>
                    </el-col>
                </el-row>

                <el-row :gutter="16" class="mt12">
                    <el-col :span="12">
                        <div class="panel">
                            <div class="panel-title">奖励状态分布</div>
                            <table class="mini-table">
                                <tbody>
                                    <tr v-for="(label, k) in REWARD_STATUS" :key="k">
                                        <td>{{ label }}</td>
                                        <td><b>{{ stats.reward?.byStatus?.[k] ?? 0 }}</b></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </el-col>
                    <el-col :span="12">
                        <div class="panel">
                            <div class="panel-title">风控分布 / 渠道</div>
                            <table class="mini-table">
                                <tbody>
                                    <tr v-for="(label, k) in RISK_LEVEL" :key="k">
                                        <td>{{ label }}</td>
                                        <td><b>{{ stats.reward?.byRisk?.[k] ?? 0 }}</b></td>
                                    </tr>
                                    <tr><td>PC 渠道</td><td><b>{{ stats.byChannel?.pc ?? 0 }}</b></td></tr>
                                    <tr><td>H5 渠道</td><td><b>{{ stats.byChannel?.h5 ?? 0 }}</b></td></tr>
                                    <tr><td>微信渠道</td><td><b>{{ stats.byChannel?.mp ?? 0 }}</b></td></tr>
                                </tbody>
                            </table>
                        </div>
                    </el-col>
                </el-row>
            </el-tab-pane>
        </el-tabs>

        <!-- 开启活动二次确认弹窗 -->
        <el-dialog v-model="activityDialogVisible" title="开启邀请活动" width="520px" destroy-on-close>
            <el-alert type="warning" :closable="false" class="tip"
                title="开启后线上用户即可参与邀请并产生真实奖励，请确认以下信息无误。" />
            <el-form label-width="110px">
                <el-form-item label="当前配置">
                    礼包 {{ cfg?.rewardDays }} 天 + {{ cfg?.rewardCharacters }} 字符，保留 {{ cfg?.packageKeepDays }} 天
                </el-form-item>
                <el-form-item label="确认文案" required>
                    <el-input v-model="activityConfirmText" placeholder="请输入「开启邀请活动」确认" />
                </el-form-item>
                <el-form-item label="开启原因" required>
                    <el-input v-model="activityReasonInput" type="textarea" :rows="3" placeholder="必填，将写入审计日志" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="activityDialogVisible = false">取消</el-button>
                <el-button type="success" :loading="switching" @click="confirmOpenActivity">确认开启</el-button>
            </template>
        </el-dialog>

        <!-- 审核弹窗 -->
        <el-dialog v-model="reviewVisible" title="风控审核" width="520px" destroy-on-close>
            <el-form label-width="90px">
                <el-form-item label="邀请人">{{ reviewRow?.inviterPhone }}</el-form-item>
                <el-form-item label="礼包内容">
                    {{ reviewRow?.packageDays }} 天 + {{ reviewRow?.packageCharacters }} 字符
                </el-form-item>
                <el-form-item label="风控等级">
                    <span :class="riskClass(reviewRow?.riskLevel)">{{ reviewRow?.riskLabel }}</span>
                    <span class="hint">{{ reviewRow?.riskReasons || '无命中信号' }}</span>
                </el-form-item>
                <el-form-item label="审核结论">
                    <el-radio-group v-model="reviewApprove">
                        <el-radio :value="true">通过并发放</el-radio>
                        <el-radio :value="false">驳回</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="审核说明" required>
                    <el-input v-model="reviewReason" type="textarea" :rows="3"
                        placeholder="必填，将写入审计日志，例如：已核实为真实用户邀请，非批量注册" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="reviewVisible = false">取消</el-button>
                <el-button type="primary" :loading="reviewing" @click="doReview">提交</el-button>
            </template>
        </el-dialog>

        <!-- 冲正弹窗 -->
        <el-dialog v-model="revokeVisible" title="冲正已发放奖励" width="520px" destroy-on-close>
            <el-alert type="warning" :closable="false" class="tip"
                title="冲正会把该奖励的额度批次标记为 revoked，用户不可再使用这部分字符；已消耗的部分不追回。" />
            <el-form label-width="90px">
                <el-form-item label="邀请人">{{ revokeRow?.inviterPhone }}</el-form-item>
                <el-form-item label="冲正原因" required>
                    <el-input v-model="revokeReason" type="textarea" :rows="3" placeholder="必填，例如：核实为同一人批量注册" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="revokeVisible = false">取消</el-button>
                <el-button type="danger" :loading="revoking" @click="doRevoke">确认冲正</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

// 后端常量镜像，保证与数据库状态字符串严格一致
const ATTR_STATUS: Record<string, string> = {
    pending: '待绑定', bound: '已绑定', rejected: '已拒绝', expired: '已过期',
}
const REWARD_STATUS: Record<string, string> = {
    pending: '待审核', approved: '已通过', granted: '已发放',
    rejected: '已驳回', failed: '发放失败', revoked: '已冲正',
}
const RISK_LEVEL: Record<string, string> = { low: '低风险', medium: '中风险', high: '高风险' }
const PACKAGE_STATE: Record<string, string> = {
    pending: '待启用', active: '使用中', exhausted: '已用尽', expired: '已过期',
}

const tab = ref('config')
const saving = ref(false)
const cfg = ref<any>(null)
const history = ref<any[]>([])
const windowState = ref<any>(null)

// 独立活动总开关状态（后端 InviteActivity）
const activity = ref<any>({ status: 'closed', precheck: null })
const activityLogs = ref<any[]>([])

const switching = ref(false)
const activityDialogVisible = ref(false)
const activityConfirmText = ref('')
const activityReasonInput = ref('')

const attrs = ref<any[]>([])
const attrTotal = ref(0)
const attrFilter = reactive({ keyword: '', status: '', page: 1, size: 20 })

const rewards = ref<any[]>([])
const rewardTotal = ref(0)
const rewardFilter = reactive({ keyword: '', status: '', risk_level: '', page: 1, size: 20 })

const stats = ref<any>({})
const range = reactive<{ from: string; to: string }>({ from: '', to: '' })

const reviewVisible = ref(false)
const reviewRow = ref<any>(null)
const reviewApprove = ref(true)
const reviewReason = ref('')
const reviewing = ref(false)

const revokeVisible = ref(false)
const revokeRow = ref<any>(null)
const revokeReason = ref('')
const revoking = ref(false)

const fmt = (v: any) => (v ? String(v).slice(0, 16) : '')
const attrTagType = (s: string) => ({ bound: 'success', pending: 'warning', expired: 'info', rejected: 'danger' } as any)[s] || 'info'
const rewardTagType = (s: string) => ({ granted: 'success', pending: 'warning', approved: 'primary', rejected: 'danger', failed: 'danger', revoked: 'info' } as any)[s] || 'info'
const packageTagType = (s: string) => ({ active: 'success', pending: 'info', exhausted: 'warning', expired: 'info' } as any)[s] || 'info'
const riskClass = (lv: string) => ({ low: 'risk-low', medium: 'risk-mid', high: 'risk-high' } as any)[lv] || ''
const rewardClass = (s: string) => ({ granted: 'c-ok', pending: 'c-warn', rejected: 'c-bad', failed: 'c-bad', revoked: 'c-muted' } as any)[s] || ''

const activityTagType = computed(() => ({ open: 'success', paused: 'warning', closed: 'info' } as any)[activity.value.status] || 'info')
const activityLabel = computed(() => ({ open: '已开启', paused: '已暂停', closed: '已关闭' } as any)[activity.value.status] || activity.value.status)
const activityReason = computed(() => activity.value.reason ? `：${activity.value.reason}` : '')

const logTagType = (s: string) => ({ open: 'success', paused: 'warning', closed: 'info' } as any)[s] || 'info'
const logLabel = (s: string) => ({ open: '开启', paused: '暂停', closed: '关闭' } as any)[s] || s

const statusAlert = computed(() => {
    const w = windowState.value
    if (!w) return { type: 'info' as const, title: '加载中', desc: '' }
    if (w.open) {
        return { type: 'success' as const, title: '活动进行中', desc: `当前 v${cfg.value?.version} 已开启，用户可通过已开启的渠道参与邀请。` }
    }
    const map: Record<string, { title: string; desc: string }> = {
        activity_closed: { title: '活动已关闭', desc: '用户端显示「活动暂未开放」，不会产生任何奖励。' },
        paused: { title: '活动已暂停', desc: '暂停后停止接受新的邀请归因，已建立的归因仍按锁定规则结算。' },
        not_configured: { title: '尚未配置', desc: '没有任何配置版本，邀请功能不可用。' },
        not_started: { title: '未到开始时间', desc: '已配置但未到开始时间，用户端显示「活动未开始」。' },
        ended: { title: '活动已结束', desc: '活动时间已过，不再产生新奖励。' },
    }
    const hit = map[w.reason]
    return {
        type: 'warning' as const,
        title: hit ? hit.title : '活动未开启',
        desc: hit ? hit.desc : String(w.reason || ''),
    }
})

const statsIsEmpty = computed(() => {
    const s = stats.value
    if (!s || !s.attr) return false
    return (s.attr.total ?? 0) === 0 && (s.reward?.grantedCount ?? 0) === 0
})

const loadConfig = async () => {
    const res: any = await get('/admin/peiyin.Invite/config')
    const d = res.data || {}
    windowState.value = d.window || null
    history.value = d.history || []
    activity.value = d.activity || { status: 'closed', precheck: null }
    activityLogs.value = d.activityLogs || []
    const c = d.current
    if (c) {
        cfg.value = {
            ...c,
            riskAutoApproveBool: Number(c.riskAutoApprove) === 1,
            channelPc: Number(c.channelPc) === 1,
            channelH5: Number(c.channelH5) === 1,
            channelMp: Number(c.channelMp) === 1,
            packageKeepDays: c.packageKeepDays ?? 30,
            startsAt: c.startsAt || '',
            endsAt: c.endsAt || '',
            rules: c.rules || '',
        }
    } else {
        cfg.value = {
            id: 0, version: 0,
            rewardDays: 3, rewardCharacters: 1000, packageKeepDays: 30,
            dailyLimit: 3, monthlyLimit: 10, attrTtlDays: 7,
            startsAt: '', endsAt: '', title: '', subtitle: '', shareDesc: '', rules: '',
            channelPc: true, channelH5: true, channelMp: false,
            riskAutoApproveBool: true, riskManualLevel: 'medium',
        }
    }
}

const saveConfig = async () => {
    const c = cfg.value
    if (!c) return
    saving.value = true
    try {
        await post('/admin/peiyin.Invite/configSave', {
            startsAt: c.startsAt || '', endsAt: c.endsAt || '',
            rewardDays: c.rewardDays, rewardCharacters: c.rewardCharacters,
            packageKeepDays: c.packageKeepDays,
            dailyLimit: c.dailyLimit, monthlyLimit: c.monthlyLimit,
            attrTtlDays: c.attrTtlDays,
            channelPc: c.channelPc ? 1 : 0,
            channelH5: c.channelH5 ? 1 : 0,
            channelMp: c.channelMp ? 1 : 0,
            title: c.title || '', subtitle: c.subtitle || '',
            shareDesc: c.shareDesc || '', rules: c.rules || '',
            riskAutoApprove: c.riskAutoApproveBool ? 1 : 0,
            riskManualLevel: c.riskManualLevel,
        })
        ElMessage.success('已保存设置（活动开关未变）')
        await loadConfig()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

// ---- 活动总开关操作 ----
const openActivityDialog = () => {
    activityConfirmText.value = ''
    activityReasonInput.value = ''
    activityDialogVisible.value = true
}

const confirmOpenActivity = async () => {
    if (activityConfirmText.value.trim() !== '开启邀请活动') {
        ElMessage.warning('请正确输入确认文案「开启邀请活动」')
        return
    }
    if (!activityReasonInput.value.trim()) {
        ElMessage.warning('请填写开启原因')
        return
    }
    switching.value = true
    try {
        await post('/admin/peiyin.Invite/activity', {
            status: 'open',
            reason: activityReasonInput.value.trim(),
            confirmText: activityConfirmText.value.trim(),
        })
        ElMessage.success('活动已开启')
        activityDialogVisible.value = false
        await loadConfig()
    } catch (e: any) {
        ElMessage.error(e?.message || '开启失败')
    } finally {
        switching.value = false
    }
}

const changeActivity = async (to: 'paused' | 'closed') => {
    const label = to === 'paused' ? '暂停' : '关闭'
    let reason = ''
    try {
        const r: any = await ElMessageBox.prompt(
            to === 'paused'
                ? '暂停后停止接受新的邀请归因，已建立的归因仍按锁定规则结算。请填写原因。'
                : '关闭后用户端显示「活动暂未开放」，不再产生任何奖励。请填写原因。',
            `${label}活动`,
            {
                type: 'warning',
                confirmButtonText: `确认${label}`,
                cancelButtonText: '取消',
                inputPlaceholder: '必填原因，将写入审计日志',
            }
        )
        reason = (r?.value || '').trim()
    } catch {
        return
    }
    if (!reason) {
        ElMessage.warning('请填写原因')
        return
    }
    switching.value = true
    try {
        await post('/admin/peiyin.Invite/activity', { status: to, reason, confirmText: '' })
        ElMessage.success(`活动已${label}`)
        await loadConfig()
    } catch (e: any) {
        ElMessage.error(e?.message || `${label}失败`)
    } finally {
        switching.value = false
    }
}

const loadAttrs = async (page = 1) => {
    attrFilter.page = page
    const res: any = await get('/admin/peiyin.Invite/attrs', { ...attrFilter })
    attrs.value = res.data?.list || []
    attrTotal.value = res.data?.total || 0
}

const loadRewards = async (page = 1) => {
    rewardFilter.page = page
    const res: any = await get('/admin/peiyin.Invite/rewards', { ...rewardFilter })
    rewards.value = res.data?.list || []
    rewardTotal.value = res.data?.total || 0
}

const loadStats = async () => {
    const res: any = await get('/admin/peiyin.Invite/stats', { from: range.from || '', to: range.to || '' })
    stats.value = res.data || {}
}

const clearRange = () => {
    range.from = ''
    range.to = ''
    loadStats()
}

const openReview = (row: any) => {
    reviewRow.value = row
    reviewApprove.value = true
    reviewReason.value = ''
    reviewVisible.value = true
}

const doReview = async () => {
    if (!reviewReason.value.trim()) {
        ElMessage.warning('请填写审核说明')
        return
    }
    reviewing.value = true
    try {
        await post('/admin/peiyin.Invite/review', {
            id: reviewRow.value.id, approve: reviewApprove.value ? 1 : 0, reason: reviewReason.value.trim(),
        })
        ElMessage.success(reviewApprove.value ? '已通过并发放' : '已驳回')
        reviewVisible.value = false
        await loadRewards(rewardFilter.page)
        await loadStats()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    } finally {
        reviewing.value = false
    }
}

const openRevoke = (row: any) => {
    revokeRow.value = row
    revokeReason.value = ''
    revokeVisible.value = true
}

const doRevoke = async () => {
    if (!revokeReason.value.trim()) {
        ElMessage.warning('请填写冲正原因')
        return
    }
    revoking.value = true
    try {
        await post('/admin/peiyin.Invite/revoke', { id: revokeRow.value.id, reason: revokeReason.value.trim() })
        ElMessage.success('已冲正')
        revokeVisible.value = false
        await loadRewards(rewardFilter.page)
        await loadStats()
    } catch (e: any) {
        ElMessage.error(e?.message || '操作失败')
    } finally {
        revoking.value = false
    }
}

// 切到哪个 tab 就加载哪个，避免一次打多个接口
watch(tab, (t) => {
    if (t === 'records') {
        loadAttrs(1)
        loadRewards(1)
    }
    if (t === 'stats') loadStats()
})

onMounted(loadConfig)
</script>

<style scoped>
.status-bar { margin-bottom: 12px; }
.status-sub { margin-left: 10px; font-weight: normal; opacity: .85; }
.invite-tabs { margin-top: 4px; }
.cfg-form { max-width: 880px; }
.switch-panel {
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 6px; padding: 14px 16px; margin-bottom: 16px;
    background: var(--el-fill-color-blank);
}
.switch-head { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.switch-label { font-weight: 600; }
.switch-reason { color: var(--el-text-color-secondary); font-size: 12px; }
.switch-actions { display: flex; gap: 8px; margin-bottom: 8px; }
.switch-block-hint { color: var(--el-color-warning); font-size: 12px; margin-bottom: 6px; }
.switch-hint { color: var(--el-text-color-secondary); font-size: 12px; }
.advanced-log { max-width: 880px; margin-top: 16px; }
.hint { margin-left: 8px; color: var(--el-text-color-secondary); font-size: 12px; }
.warn-inline { margin-top: 4px; color: var(--el-color-warning); font-size: 12px; }
.sep { margin: 0 6px; color: var(--el-text-color-secondary); }
.list-bar { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; flex-wrap: wrap; }
.bar-label { color: var(--el-text-color-secondary); font-size: 13px; }
.bar-hint { margin-left: auto; color: var(--el-text-color-secondary); font-size: 12px; }
.muted { color: var(--el-text-color-placeholder); }
.ml6 { margin-left: 6px; }
.pager { margin-top: 12px; justify-content: flex-end; }
.sub-line { color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.5; }
.c-days { color: #c2410c; }
.c-chars { color: #0369a1; }
.c-ok { color: #16a34a; }
.c-warn { color: #d97706; }
.c-bad { color: #dc2626; }
.c-muted { color: var(--el-text-color-secondary); }
.risk-low { color: #16a34a; }
.risk-mid { color: #d97706; }
.risk-high { color: #dc2626; font-weight: 600; }
.warn-text { color: var(--el-color-warning); font-weight: 600; }
.err-hint { color: var(--el-color-danger); font-size: 12px; }
.tip { margin-bottom: 12px; }
.mt12 { margin-top: 12px; }
.pad12 { padding: 12px; }
.stat-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; }
.stat-card {
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 6px; padding: 12px 14px; background: var(--el-fill-color-blank);
}
.stat-label { font-size: 12px; color: var(--el-text-color-secondary); }
.stat-value { font-size: 24px; font-weight: 600; line-height: 1.4; }
.stat-foot { font-size: 12px; color: var(--el-text-color-secondary); }
.panel {
    border: 1px solid var(--el-border-color-lighter); border-radius: 6px;
    padding: 10px 12px; background: var(--el-fill-color-blank);
}
.panel-title { font-size: 13px; font-weight: 600; margin-bottom: 8px; }
.mini-table { width: 100%; border-collapse: collapse; font-size: 12px; }
.mini-table th, .mini-table td {
    border-bottom: 1px solid var(--el-border-color-lighter);
    padding: 5px 6px; text-align: left;
}
.mini-table th { background: var(--el-fill-color-lighter); font-weight: 500; }
.mini-table tr:last-child td { border-bottom: none; }
@media (max-width: 1440px) {
    .stat-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
</style>
