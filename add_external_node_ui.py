# -*- coding: utf-8 -*-
"""向后台前端 dist 注入「外部单节点链接导入」入口和外部节点状态徽标。

与 strip_admin_ui.py 相同的策略：
  - 只做字符串级精确替换，所有目标片段必须恰好匹配 1 次；
  - 幂等：已注入过时直接跳过；
  - 默认 dry-run，加 --apply 才写盘。

改动内容：
  1. 节点管理工具栏右侧加「导入链接」按钮 + ResponsiveDialog 多行粘贴框，
     调用后端 POST /server/manage/importLinks，导入完成后刷新列表。
  2. 节点状态圆点新增状态码 3（蓝色），三种语言包 columns.status 增加「外部节点」。
"""
import sys

DRY = '--apply' not in sys.argv
BASE = 'public/assets/admin'
BUNDLE = BASE + '/assets/index-CEIYH7i8.js'


def apply_edits(path, edits, already_marker):
    s = open(path, encoding='utf-8').read()
    if already_marker and already_marker in s:
        print(f'[SKIP] {path} 已包含目标标记，跳过')
        return
    orig = s
    for desc, old, new in edits:
        n = s.count(old)
        if n != 1:
            raise SystemExit(f'[FAIL] {path} [{desc}] 匹配 {n} 次（要求恰好 1 次），已中止，未写入任何文件')
        s = s.replace(old, new, 1)
        print(f'[OK] {path} -> {desc}')
    if not DRY and s != orig:
        open(path, 'w', encoding='utf-8', newline='').write(s)
        print(f'       已写入 {path}')


# ---------------------------------------------------------------------------
# 1. JS bundle：导入按钮 + 弹窗 + 工具栏挂载 + 状态 3 颜色
# ---------------------------------------------------------------------------

EXT_IMPORT_COMPONENT = r'''function ExtImportBtn({refetch:e}){
const[t,o]=H.useState(!1),[n,i]=H.useState(""),[r,s]=H.useState(!1),[a,l]=H.useState(null);
const d=async()=>{
if(r||!n.trim())return;
s(!0);l(null);
try{
const c=await RL(OL()+"/server/manage/importLinks",{links:n}),u=c&&c.data?c.data:null;
if(u){
if(u.created>0){gE.success("成功导入 "+u.created+" 个外部节点");e&&e();i("");}
const f=Array.isArray(u.failed)?u.failed:[];
l(f.length?f:null);
if(!f.length&&u.created>0){o(!1);}
}
}catch(c){
const u=c&&c.errors?Object.values(c.errors).flat().join("；"):c&&c.message?c.message:null;
l([{link:"请求失败",message:u||"请检查链接格式或网络连接"}]);
}finally{s(!1)}
};
return Q.jsxs(Q.Fragment,{children:[
Q.jsx(Lf,{variant:"outline",size:"sm",onClick:()=>{i("");l(null);o(!0)},children:"导入链接"}),
Q.jsx(htt,{open:t,onOpenChange:o,children:Q.jsxs(ptt,{className:"sm:max-w-xl",children:[
Q.jsxs(mtt,{children:[
Q.jsx(_tt,{children:"导入外部节点分享链接"}),
Q.jsx(vtt,{children:"支持 vless://、vmess://、ss://，每行一条（也可一次粘贴多条）。导入后随订阅下发，使用链接自带固定 UUID/密码，不交由本地面板 XrayR 托管。"})
]}),
Q.jsxs("div",{className:"space-y-3",children:[
Q.jsx("textarea",{value:n,onChange:e=>i(e.target.value),rows:6,placeholder:"vless://uuid@host:8443?security=tls&type=ws#名称",className:"w-full rounded-md border bg-background px-3 py-2 font-mono text-xs focus:outline-none focus:ring-2 focus:ring-ring"}),
a&&a.length>0&&Q.jsx("div",{className:"max-h-40 overflow-auto rounded-md border border-destructive/40 bg-destructive/10 p-2 text-xs text-destructive",children:a.map((x,idx)=>Q.jsxs("div",{className:"mb-1 last:mb-0",children:[Q.jsx("div",{className:"font-mono break-all opacity-80",children:x.link}),Q.jsx("div",{children:x.message})]},idx))})
]}),
Q.jsxs(ftt,{children:[
Q.jsx(Lf,{variant:"outline",onClick:()=>o(!1),disabled:r,children:"取消"}),
Q.jsx(Lf,{onClick:d,disabled:r||!n.trim(),children:r?"导入中...":"确认导入"})
]})
]})})
]});
}
'''

V5T_OLD = 'V5t={0:"bg-destructive/80 shadow-sm shadow-destructive/50",1:"bg-yellow-500/80 shadow-sm shadow-yellow-500/50",2:"bg-emerald-500/80 shadow-sm shadow-emerald-500/50"}'
V5T_NEW = V5T_OLD[:-1] + ',3:"bg-sky-500/80 shadow-sm shadow-sky-500/50"}'

SORT_BOX_OLD = 'e.getRowCount()>0&&Q.jsx("div",{className:"hidden items-center gap-2 md:flex",children:Q.jsx(Lf,{variant:"outline",onClick:n,size:"sm",children:c("toolbar.sort.edit")})})'
SORT_BOX_NEW = 'Q.jsx("div",{className:"flex items-center gap-2",children:[Q.jsx(ExtImportBtn,{refetch:t}),e.getRowCount()>0&&Q.jsx(Lf,{variant:"outline",onClick:n,size:"sm",children:c("toolbar.sort.edit")})]})'

apply_edits(
    BUNDLE,
    [
        ('状态圆点增加外部节点蓝色', V5T_OLD, V5T_NEW),
        ('节点管理工具栏加入导入链接按钮', SORT_BOX_OLD, SORT_BOX_NEW),
        ('注入导入弹窗组件 ExtImportBtn', 'function x5t({table:e,refetch:t', EXT_IMPORT_COMPONENT + 'function x5t({table:e,refetch:t'),
    ],
    'function ExtImportBtn(',
)

# ---------------------------------------------------------------------------
# 2. 多语言：columns.status 增加 3 = 外部节点
# ---------------------------------------------------------------------------
LOCALE_LABELS = {
    'zh-CN.js': ('"1": "无人使用或异常",\n        "2": "运行正常"', '"1": "无人使用或异常",\n        "2": "运行正常",\n        "3": "外部节点"'),
    'en-US.js': ('"1": "Unused or Abnormal",\n        "2": "Running Normal"', '"1": "Unused or Abnormal",\n        "2": "Running Normal",\n        "3": "External Node"'),
    'ru-RU.js': ('"1": "Не используется или ошибка",\n        "2": "Работает нормально"', '"1": "Не используется или ошибка",\n        "2": "Работает нормально",\n        "3": "Внешний узел"'),
}
for fname, (old_block, new_block) in LOCALE_LABELS.items():
    apply_edits(
        BASE + '/locales/' + fname,
        [('columns.status 增加 3', old_block, new_block)],
        '"3": "外部节点"' if fname == 'zh-CN.js' else ('"3": "External Node"' if fname == 'en-US.js' else '"3": "Внешний узел"'),
    )

# ---------------------------------------------------------------------------
# 3. Cache-busting：站点静态资源带 max-age=14400，原地改同名 JS 会被浏览器/CF 旧缓存命中。
#    将打过补丁的 bundle 另存为新文件名并更新 manifest.json / index.html，保证 HTML 引用新 URL。
# ---------------------------------------------------------------------------
import json

manifest_path = BASE + '/manifest.json'
index_html_path = BASE + '/index.html'
NEW_BUNDLE_REL = 'assets/index-CEIYH7i8-ext1.js'

manifest = json.loads(open(manifest_path, encoding='utf-8').read())
if manifest['index.html']['file'] != NEW_BUNDLE_REL:
    manifest['index.html']['file'] = NEW_BUNDLE_REL
    print('[OK] manifest.json 指向新的 cache-busted 文件名')

src_bundle = open(BUNDLE, 'rb').read()
new_bundle_path = BASE + '/' + NEW_BUNDLE_REL
import os
existing = open(new_bundle_path, 'rb').read() if os.path.exists(new_bundle_path) else None
if existing != src_bundle:
    if not DRY:
        open(new_bundle_path, 'wb').write(src_bundle)
    print('[OK] 写出新 JS bundle 文件 ' + NEW_BUNDLE_REL)

idx_html = open(index_html_path, encoding='utf-8').read()
if NEW_BUNDLE_REL not in idx_html:
    idx_html_new = idx_html.replace('assets/index-CEIYH7i8.js', NEW_BUNDLE_REL)
    if not DRY:
        open(index_html_path, 'w', encoding='utf-8', newline='').write(idx_html_new)
    print('[OK] index.html 脚本引用更新为 ' + NEW_BUNDLE_REL)

if not DRY:
    open(manifest_path, 'w', encoding='utf-8', newline='').write(json.dumps(manifest, ensure_ascii=False, indent=2))

print('完成（dry-run=%s）' % DRY)
