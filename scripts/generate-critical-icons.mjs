import fs from 'node:fs';
import vm from 'node:vm';
const names = ['chevron-down','chevron-left','chevron-right','home-smile','search-lg','plus-square-dashed','message-chat-circle','message-circle-02','heart','share-06','dots-horizontal','bell-01','bell-02','plus','play','pause','volume-max','volume-x','eye','check-verified-01','check-verified-02','arrow-left','arrow-right','x-close','refresh-cw-01'];
const maps={social:{}};
for(const type of ['solid','line']) {
    let code=fs.readFileSync(`resources/js/spa/assets/icons/styles/${type}.js`,'utf8');
    code=code.replace(/import\s+(\w+)\s+from\s+['"]([^'"]+)['"];?/g,(_,name,file)=>`const ${name}=${JSON.stringify(fs.readFileSync(file.replace(/^\//,'').replace(/\?raw$/,''),'utf8'))};`);
    const full=vm.runInNewContext(code.replace('export default','globalThis.result =')+';result',{}, {timeout:1000});
    maps[type]=Object.fromEntries(names.filter(n=>full[n]).map(n=>[n,full[n]]));
}
fs.writeFileSync('resources/js/spa/assets/icons/critical.js','// Generated from the existing icon paths by scripts/generate-critical-icons.mjs.\nexport const criticalIcons = '+JSON.stringify(maps)+';\n');
