<template>
    <div class="page--settings">
        <div class="page-head">
            <div class="page-title">品牌与客服</div>
            <div class="page-title-desc">客服邮箱对外展示；修改后需同步修订协议正文。</div>
        </div>

        <!-- 品牌信息：只读，来自服务端配置 -->
        <div class="panel-card">
            <div class="card-title">品牌信息</div>
            <el-descriptions :column="1" border size="small">
                <el-descriptions-item label="产品名称">{{ brand || '未配置' }}</el-descriptions-item>
            </el-descriptions>
            <div class="block-help">此处不可修改。</div>
        </div>

        <!-- 客服联系方式：可编辑 -->
        <div class="panel-card">
            <div class="card-title">客服联系方式</div>
            <el-form :model="form" class="set-form" label-width="110px" @submit.prevent>
                <el-form-item label="客服邮箱">
                    <el-input v-model="form.email" class="field" maxlength="100" placeholder="如 service@example.com" />
                </el-form-item>
                <el-form-item label="渠道说明">
                    <el-input v-model="form.channel" class="field" maxlength="20" placeholder="邮箱 / 微信 / 电话" />
                </el-form-item>
                <el-form-item>
                    <div class="form-actions">
                        <el-button type="primary" :loading="saving" @click="save">保存客服信息</el-button>
                    </div>
                </el-form-item>
            </el-form>
        </div>
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import createAxios from '/@/utils/axios'

const get = (url: string, params?: any) => createAxios({ url, method: 'get', params })
const post = (url: string, data: any) => createAxios({ url, method: 'post', data })

const brand = ref('')
const saving = ref(false)
const form = reactive({ email: '', channel: '' })

const load = async () => {
    const res: any = await get('/admin/peiyin.Brand/index')
    brand.value = res.data?.brand || ''
    form.email = res.data?.support?.email || ''
    form.channel = res.data?.support?.channel || ''
}
const save = async () => {
    saving.value = true
    try {
        const res: any = await post('/admin/peiyin.Brand/support', { email: form.email, channel: form.channel })
        ElMessage.success(res?.msg || '已保存')
        await load()
    } catch (e: any) {
        ElMessage.error(e?.message || '保存失败')
    } finally {
        saving.value = false
    }
}
onMounted(load)
</script>
