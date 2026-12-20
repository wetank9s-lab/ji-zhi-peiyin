import test from 'node:test'
import assert from 'node:assert/strict'
import {countCharacters,priceYuan,addMonthsClampedIso,consumeGrants,remainingFromGrants,isExpired} from '../src/domain/rules.mjs'
test('Unicode 字符计数包含标点空格和换行，非 UTF-8 字节数',()=>{
 assert.equal(countCharacters('你好，A \n'),6)
 assert.equal(countCharacters('𠮷'),1)
})
test('人民币展示保持分精度，不把 19.5 显示成 19',()=>{
 assert.equal(priceYuan(1950),'19.5');assert.equal(priceYuan(3900),'39');assert.equal(priceYuan(10901),'109.01')
})
test('按最早到期消耗，忽略已经过期额度，不修改原账本',()=>{
 const now=Date.parse('2026-01-10T00:00:00Z')
 const grants=[{id:'paid',remaining:20000,expiresAt:'2026-02-01T00:00:00Z'},{id:'gift',remaining:1000,expiresAt:'2026-01-12T00:00:00Z'},{id:'old',remaining:9000,expiresAt:'2026-01-09T00:00:00Z'}]
 const next=consumeGrants(grants,1200,now)
 assert.equal(next.find(g=>g.id==='gift').remaining,0)
 assert.equal(next.find(g=>g.id==='paid').remaining,19800)
 assert.equal(next.find(g=>g.id==='old').remaining,9000)
 assert.equal(grants[1].remaining,1000)
 assert.equal(remainingFromGrants(next,now),19800)
})
test('额度不足、负数或小数字符不能扣量',()=>{
 const g=[{remaining:10,expiresAt:'2099-01-01T00:00:00Z'}]
 assert.throws(()=>consumeGrants(g,11),/不足/);assert.throws(()=>consumeGrants(g,-1));assert.throws(()=>consumeGrants(g,1.5));assert.equal(g[0].remaining,10)
})
test('有效期采用半开区间，到期瞬间不能继续使用',()=>{
 const at='2026-01-10T12:00:00Z',now=Date.parse(at)
 assert.equal(isExpired(at,now),true)
 assert.equal(remainingFromGrants([{remaining:100,expiresAt:at}],now),0)
})
test('月底续期截断到目标月最后一天，不溢出到三月',()=>{
 assert.equal(addMonthsClampedIso('2026-01-31T08:30:00Z',1),'2026-02-28T08:30:00.000Z')
 assert.equal(addMonthsClampedIso('2024-01-31T08:30:00Z',1),'2024-02-29T08:30:00.000Z')
 assert.equal(addMonthsClampedIso('2026-01-31T08:30:00Z',2),'2026-03-31T08:30:00.000Z')
})
