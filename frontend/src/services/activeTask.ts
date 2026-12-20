/**
 * 进行中任务的「同一次操作标识」持久化。
 *
 * 为什么需要：`activeWork` 只活在页面内存里，用户刷新 H5、或在微信里杀掉小程序
 * 再回来，就再也找不到那个还在跑的任务——既看不到进度，也不敢重新提交。
 * 规格要求「保存 taskId/同一次操作标识，刷新先查旧任务」。
 *
 * 这里只存最少信息，且按账号隔离：换账号登录不会读到上一个人的任务。
 * 不参与任何扣费/终态判断——恢复时一律服务端 `/works/:id` 的结果为准。
 */
const KEY='peiyin-box-active-task'

export interface ActiveTaskRecord{taskId:string;accountId:string;createdAt:number}

function accountTag(accountId:string){return String(accountId||'')}

export const activeTask={
  read(accountId:string):ActiveTaskRecord|null{
    if(!accountId)return null
    try{
      const raw=uni.getStorageSync(KEY)
      if(!raw)return null
      const r=(typeof raw==='string'?JSON.parse(raw):raw) as ActiveTaskRecord
      if(!r||!r.taskId)return null
      // 账号不一致直接丢弃：不跨账号暴露别人的任务
      if(accountTag(r.accountId)!==accountTag(accountId)){try{uni.removeStorageSync(KEY)}catch{}return null}
      return r
    }catch{return null}
  },
  write(taskId:string,accountId:string){
    if(!taskId||!accountId)return
    try{uni.setStorageSync(KEY,JSON.stringify({taskId,accountId:accountTag(accountId),createdAt:Date.now()}))}catch{}
  },
  clear(){try{uni.removeStorageSync(KEY)}catch{}}
}
