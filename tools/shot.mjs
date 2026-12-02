import { chromium } from '@playwright/test';
const out=process.argv[2]; const b=await chromium.launch(); 
for (const [name,path,w,h,full] of [['home-1440','/',1440,900,true],['home-390','/',390,844,true],['doctor-1440','/about/doctors/kang-insik/',1440,900,true],['t2-1440','/general/wisdom-tooth/',1440,900,true],['hours-390','/guide/hours/',390,844,true]]){
  const p=await b.newPage({viewport:{width:w,height:h}}); await p.goto('http://127.0.0.1:9412'+path,{waitUntil:'networkidle'}); await p.screenshot({path:`${out}/${name}.png`,fullPage:full}); await p.close(); }
await b.close();
