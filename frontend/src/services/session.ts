const KEY='peiyin-box-token'
export const session={get:():string=>uni.getStorageSync(KEY)||'',set:(token:string)=>uni.setStorageSync(KEY,token),clear:()=>uni.removeStorageSync(KEY)}
