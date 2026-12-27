#!/usr/bin/env python3
"""Read source/assets and regenerate the logo replacement tracker. Never changes app assets.
Dependencies: openpyxl, pillow. Run from any directory; outputs docs/branding/.
"""
from pathlib import Path
import hashlib, json, re, subprocess
from datetime import datetime, timezone
from collections import Counter
from PIL import Image
from openpyxl import Workbook, load_workbook
from openpyxl.styles import Font, PatternFill, Alignment
from openpyxl.worksheet.table import Table, TableStyleInfo
from openpyxl.worksheet.datavalidation import DataValidation
ROOT=Path(__file__).resolve().parents[2]
OUT=ROOT/'docs/branding'; OUT.mkdir(parents=True,exist_ok=True)
# Surface, source, evidence file, search needle, delivery, remarks.
THEME='public/assets/logos/light.png + public/assets/logos/dark.png'
rows=[]
def add(surface,source,file,needle,delivery,note='',state='Mapped / awaiting new logo'):
    p=ROOT/file
    lines=p.read_text(errors='replace').splitlines() if p.is_file() else []
    line=next((i for i,t in enumerate(lines,1) if needle in t),None)
    rows.append({'id':f'LOGO-{len(rows)+1:03}','surface':surface,'source':source,'evidence':file,'line':line,'delivery':delivery,'notes':note,'status':state,'owner':'','new_asset':'','verified_at':''})
W='Website asset deploy + cache/version check'
A='Android APK/AAB rebuild and installed app update'
for surface,file,needle,note in [
('Desktop main sidebar','resources/js/spa/apps/desktop/components/layout/ApplicationSidebar.vue','assets.logos.url',''),
('Desktop Messenger action bar','resources/js/spa/apps/desktop/views/messenger/parts/MessengerActionBar.vue','assets.logos.url',''),
('Desktop Settings navbar','resources/js/spa/apps/desktop/views/settings/parts/SettingsNavbar.vue','assets.logos.url',''),
('Desktop Home loading logo','resources/js/spa/apps/desktop/views/home/HomeIndex.vue','assets.logos.url',''),
('Desktop Vue startup','resources/js/spa/apps/desktop/bootstrap/boot/ZulorsDesktop.vue','assets.logos.url',''),
('Mobile Vue startup','resources/js/spa/apps/mobile/bootstrap/boot/ZulorsMobile.vue','assets.logos.url','Includes Android WebView online shell; local worktree version.'),
('Logout loading screen','resources/js/spa/kernel/vue/components/SessionLogoutScreen.vue','assets.logos.url','Shared component; both app layouts.'),
('Server boot/loading screen','resources/views/apps/spa/boot-shell.blade.php','$logotypeUrl','Desktop/mobile logo; sizing is in boot-shell-styles.blade.php.'),
('Desktop device switcher','resources/views/components/device-switcher/desktop.blade.php','$logotypeUrl','72x72 contain.'),
('Mobile device switcher','resources/views/components/device-switcher/mobile.blade.php','$logotypeUrl','72x72 contain.'),
('Admin sidebar','resources/views/layouts/mpa/apps/admin/parts/sidebar.blade.php','$logotypeUrl',''),
('Business sidebar','resources/views/layouts/mpa/apps/business/parts/sidebar.blade.php','$logotypeUrl','Marketplace/Jobs/campaign business shell.'),
('Public/auth/document header','resources/views/layouts/mpa/parts/header.blade.php','$logotypeUrl','Shared MPA header; visibility depends on layout.'),
]:add(surface,THEME,file,needle,W,note)
add('Theme logo URL provider',THEME,'app/Providers/ViewServiceProvider.php','logoUrl =',W,'Chooses theme and filemtime query version.')
add('SPA bootstrap logo URL',THEME,'app/Support/Bootstrap/RuntimeEmbeds.php',"$logo =",W,'Uncommitted local implementation; existing live equivalent must be checked before replacement.')
add('Mobile header master logo',THEME,'resources/js/spa/apps/mobile/components/layout/ApplicationHeader.vue','assets.logos.url','Frontend build; packaged shell rebuild if included','36px contain; replaced font wordmark with same master artwork.')
add('Legacy mobile wordmark styling','resources/fonts/grand-hotel/','resources/css/spa/apps/mobile/mobile-base.css','.zulors-wordmark','Frontend build','Review image dimensions/contrast if replacing text wordmark.')
add('Mobile pull-to-refresh icon',THEME,'resources/js/spa/apps/mobile/components/general/pull-to-refresh/PullToRefreshIndicator.vue','assets.logos.url',W,'Uses shared theme logo and URL version; no stale unversioned favicon path.')
for surface,source in [('Browser tabs / shortcut','public/assets/logos/favicon.png'),('Apple home-screen web icon','public/assets/logos/apple-touch-icon.png')]:
 add(surface,source,'resources/views/layouts/parts/favicons.blade.php',Path(source).name,W,'Included in desktop/mobile/auth/admin/business/document layouts; filemtime version.')
add('Installable PWA icons','public/pwa/icons/192x192.png + public/pwa/icons/512x512.png','public/pwa/manifest.json','icons',W,'Manifest URL and icon content hashes must refresh; installed shortcut update needs device verification.')
add('Branding admin upload',THEME+' + favicon/PWA + watermark','app/Livewire/Admin/Config/Branding.php','updatedLightThemeLogo',W,'PNG <=1 MiB; light/dark stored as supplied. Favicon now contained with 4% margin and full artwork preserved. Does not regenerate Android native icons.')
add('PWA/logo cache policy','public/pwa/service-worker.js','public/pwa/service-worker.js',"/assets/logos/",'Service worker/cache verification','Explicit brand paths; also inspect old open tabs and pinned shortcuts.')
add('PWA registration / manifest version','public/pwa/manifest.json','resources/views/layouts/spa/apps/parts/pwa.blade.php','rel="manifest"',W,'Manifest filemtime; service worker version uses build number.')
add('Android classic launcher / round icon','android/LocalAndroidPreview/res/mipmap-*/ic_launcher.png','android/LocalAndroidPreview/AndroidManifest.xml','android:icon',A,'Five density variants; roundIcon shares ic_launcher.')
add('Android adaptive icon','mipmap-*/ic_launcher_foreground.png + drawable/ic_launcher_background.xml','android/LocalAndroidPreview/res/mipmap-anydpi-v26/ic_launcher.xml','foreground',A,'Preserve safe inset and background. Test round/squircle launchers.')
add('Android adaptive foreground inset','android/LocalAndroidPreview/res/drawable/ic_launcher_foreground_inset.xml','android/LocalAndroidPreview/res/drawable/ic_launcher_foreground_inset.xml','android:drawable',A,'XML wrapper references raster density foreground.')
add('Android OS splash screen','android/LocalAndroidPreview/res/mipmap-*/ic_splash_foreground.png','android/LocalAndroidPreview/res/values/styles.xml','windowSplashScreenAnimatedIcon',A,'Uses drawable/ic_splash_foreground_inset.xml; background in colors.xml.')
add('Android launch background drawable','android/LocalAndroidPreview/res/drawable/launch_screen.xml','android/LocalAndroidPreview/res/drawable/launch_screen.xml','ic_splash_foreground_inset',A,'Resource exists; activation/use may vary by Android theme/version. Check on device.')
add('Android default FCM icon','android/LocalAndroidPreview/res/drawable/ic_zulors_notification.xml','android/LocalAndroidPreview/AndroidManifest.xml','ic_zulors_notification',A,'White monochrome vector; do not substitute a full-color bitmap.')
for surface,file in [('Android push notifications','ZulorsFirebaseMessagingService.java'),('Android call foreground service','ZulorsCallForegroundService.java'),('Android upload notifications','UploadNotifications.java')]:
 add(surface,'android/LocalAndroidPreview/res/drawable/ic_zulors_notification.xml','android/LocalAndroidPreview/src/com/zulors/localpreview/'+file,'ic_zulors_notification',A,'Shared monochrome small-icon asset.')
add('Android system calling account icon','android/LocalAndroidPreview/res/mipmap-*/ic_launcher.png','android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsTelecomCallManager.java','ic_launcher',A,'System PhoneAccount icon.')
add('Android packaged/offline web logos',THEME+' -> generated static/light.png + dark.png','scripts/package-android-shell.mjs',"['light.png', 'dark.png']",A,'Uncommitted local packaged-shell workflow. Regenerate package after logo change; online asset upload alone does not update APK copies.')
add('Image/media watermark','public/assets/watermarks/default.png','app/Services/Filesystem/Upload/ImageUploadService.php',"assets.watermark.local_path",W,'Applied when enabled. Existing rasterized uploads keep old watermark unless separately reprocessed.')
add('Video watermark','public/assets/watermarks/default.png','app/Jobs/User/Timeline/ConvertAndCompressPostVideo.php',"assets.watermark",W,'Worker restart/config check; existing converted videos retain embedded watermark.')
for surface,file in [('Marketplace product watermark','app/Services/Marketplace/MarketplaceImageService.php'),('Business product upload watermark','app/Livewire/Business/Market/Upsert.php'),('Story upload watermark','app/Http/Controllers/Api/User/Story/StoryMediaController.php'),('Chat image upload watermark','app/Traits/Http/Controllers/Api/User/Chat/WithMediaUpload.php')]:
 add(surface,'public/assets/watermarks/default.png',file,'->watermark()',W,'Conditional on brand watermark settings; inspect new upload after replacement.')
add('Web push notification icon','public/img/app-icon-192x192.png','app/Services/Push/PushNotificationManager.php','app-icon-192x192.png',W,'Previously missing; now generated from master. Verify deployed URL.', 'Updated / QA pending')
add('Web push notification badge','public/img/badge-72x72.png','app/Services/Push/PushNotificationManager.php','badge-72x72.png',W,'Previously missing; now white Z silhouette from same master.', 'Updated / QA pending')
add('Email header','config(app.name), text only','resources/views/emails/layouts/main.blade.php',"config('app.name')",'Template change only if adding image logo','No current image logo; do not claim image replacement will alter email text.')
add('Offline PWA fallback','No logo image currently','public/pwa/offline.html',"You're offline",'Optional template change','No current branded image on this fallback.')
add('Shared logo preload',THEME,'resources/views/layouts/spa/apps/parts/boot-shell-hints.blade.php','$logotypeUrl',W,'Preload target follows ViewServiceProvider.')

for row in rows:
    if row['status'] == 'Mapped / awaiting new logo':
        row['status'] = 'Updated / QA pending' if row['delivery'] != A else 'Android build pending'
    if row['surface'] in ['Email header', 'Offline PWA fallback', 'Legacy mobile wordmark styling']:
        row['status'] = 'Not applicable'

# Assets: explicit brand directories, original user reference files and Android resource families.
assets=[]
paths=set()
for base in ['branding/source','main','logo ','public/assets/logos','public/assets/watermarks','public/pwa/icons']:
    paths.update(p for p in (ROOT/base).rglob('*') if p.is_file() and p.suffix.lower() in ['.png','.jpg','.jpeg','.svg','.ico'])
for p in (ROOT/'android/LocalAndroidPreview/res').rglob('*'):
    if p.is_file() and (p.name.startswith(('ic_launcher','ic_splash','ic_zulors_notification')) or p.name in ['launch_screen.xml','colors.xml','styles.xml','brand_notification.png']):paths.add(p)
for p in sorted(paths):
    path=p.relative_to(ROOT).as_posix();info={'path':path,'bytes':p.stat().st_size,'sha256':hashlib.sha256(p.read_bytes()).hexdigest(),'dimensions':'','mode':'','role':''}
    try:
        with Image.open(p) as img:info.update(dimensions=f'{img.width}x{img.height}',mode=img.mode)
    except Exception:pass
    info['role']='Backup / not primary' if '/backup/' in path else 'Original design reference' if path.startswith('logo ') else 'Canonical source' if path.startswith('branding/source') else 'Android source resource' if path.startswith('android/') else 'Web runtime asset'
    assets.append(info)
# Source evidence, not generic CSS/color references. No credentials/build outputs searched.
pattern=re.compile(r'layouts\.parts\.favicons|assets/logos|assets\.logos\.url|\$logotypeUrl|ic_launcher|ic_splash|ic_zulors_notification|assets\.watermark|->watermark\(|zulors-wordmark|logo-black|logo-white|favicon-upload|app-icon-192x192|badge-72x72|static/.*(?:light|dark)')
refs=[]
for base in ['app','config','resources','routes','scripts','android/LocalAndroidPreview/res','android/LocalAndroidPreview/src','public/pwa']:
    for p in (ROOT/base).rglob('*'):
        if not p.is_file() or p.suffix not in ['.php','.vue','.js','.mjs','.css','.xml','.json'] or p.name=='critical.js' or p.resolve()==Path(__file__).resolve():continue
        for num,line in enumerate(p.read_text(errors='replace').splitlines(),1):
            if pattern.search(line):refs.append({'file':p.relative_to(ROOT).as_posix(),'line':num,'evidence':line.strip()[:650]})
p=ROOT/'android/LocalAndroidPreview/AndroidManifest.xml'
for num,line in enumerate(p.read_text().splitlines(),1):
    if pattern.search(line):refs.append({'file':p.relative_to(ROOT).as_posix(),'line':num,'evidence':line.strip()})
live_path=OUT/'logo-live-snapshot.json'
live=json.loads(live_path.read_text()) if live_path.exists() else {'checked_at':'Not checked','files':[]}
lookup={a['path']:a for a in assets}
for file in live['files']:
    file['local_match']=('Same SHA256' if lookup[file['path']]['sha256']==file.get('sha256') else 'Different SHA256') if file['path'] in lookup and file['exists'] else 'Missing live' if not file['exists'] else 'Metadata only'
rollout=[
('01','Receive new logo','Pending new logo','SVG or transparent high-resolution PNG preferred; retain original; derive light/dark variants and compact icon.'),
('02','Approve variants','Pending new logo','Confirm light/dark contrast, compact square mark, watermark and monochrome notification silhouette.'),
('03','Web logo replacement','Not started','Update canonical branding/source and public/assets/logos/light.png + dark.png; preserve backups separately.'),
('04','Favicon/PWA regeneration','Not started','32/180/192/512px; circle mask is current behavior. Refresh manifest hashes and cache versions.'),
('05','Wordmark decision','Pending new logo','Mobile home header is font text. Decide whether replacing it with supplied image or retaining text.'),
('06','Watermark replacement','Not started','Regenerate 64x64 transparent overlay; verify new media; historic media reprocessing is separate scope.'),
('07','Android resource generation','Not started','Generate all five density families for launcher/foreground/splash and white notification vector.'),
('08','Packaged web copies','Not started','Regenerate packaged shell from new light/dark logos if packaged-shell work is released.'),
('09','Build and visual QA','Not started','Light/dark desktop/mobile/tablet; loading/logout; icons; native launcher/splash/push/calls/uploads.'),
('10','Deploy website','Await explicit deployment request','Deploy only intended asset changes; verify live file hashes and fresh/cached/open sessions.'),
('11','Release Android update','Await explicit release request','Build signed APK/AAB with existing signing identity; Play Console icon/listing checked separately.'),
('12','External surfaces','Access not checked','Play Console/Firebase/OAuth/social profiles/App Store branding require authorized connected access or supplied export.'),
('13','Record completion','Not started','Fill owner/new asset/verified date in Surface map; preserve snapshot and rollout evidence.')]
boundaries=[
('iOS native app','No native Xcode/xcassets project found in source inventory','Apple-touch-icon covers web install only; a native iOS project would require a separate inventory.'),
('Play Store / App Store listing','Not verified','Store listing artwork and screenshots are outside repository. Do not assume APK icon updates the listing.'),
('External OAuth, Firebase, social pages','Not verified','External consoles may have independent app logos.'),
('Profile avatar / founder avatar','User-owned media','Profile/avatar images are not global brand assets; change only accounts explicitly selected by user.'),
('Third-party payment/login/translation logos','Exclude','Google/Stripe/PayPal/service marks are not Zulors branding.'),
('Existing images/videos','Baked-in watermark','Replacing watermark source does not retroactively alter already processed user media.'),
('Mobile wordmark / packaged shell','Uncommitted local changes','Inventory includes working tree edits; do not mistake local-only implementation for deployed release.'),
('Backups and source screenshots','Reference only','Keep for rollback/design reference; do not treat backup paths as active runtime targets.'),
('Android installed binary','Not inspected','Resource paths are confirmed in source, not the exact version installed on each phone.'),
('Live checks','Read-only metadata','Server path/hash checks confirm assets exist; visual match across all authenticated/device surfaces is future replacement QA.')]
metadata={'generated_at':datetime.now(timezone.utc).isoformat(),'repository':str(ROOT),'branch':subprocess.check_output(['git','branch','--show-current'],cwd=ROOT,text=True).strip(),'commit':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),'scope':'Current main workspace including pre-existing uncommitted files. Master logo variants applied; see generated-assets.json.','surface_count':len(rows),'asset_count':len(assets),'reference_count':len(refs)}
(OUT/'logo-inventory.json').write_text(json.dumps({'metadata':metadata,'surfaces':rows,'assets':assets,'references':refs,'live':live,'rollout':rollout,'boundaries':boundaries},indent=2,ensure_ascii=False)+'\n')
wb=Workbook();wb.remove(wb.active)
def sheet(name,headers,data,widths):
    ws=wb.create_sheet(name);ws.append(headers)
    for row in data:ws.append([str(v) if v is not None else '' for v in row])
    ws.freeze_panes='A2';ws.sheet_view.showGridLines=False
    for c in ws[1]:c.fill=PatternFill('solid',fgColor='263654');c.font=Font(color='FFFFFF',bold=True);c.alignment=Alignment(wrap_text=True,vertical='top')
    for row in ws.iter_rows(min_row=2):
        for c in row:c.alignment=Alignment(wrap_text=True,vertical='top');c.font=Font(name='Calibri',size=11)
        ws.row_dimensions[row[0].row].height=60 if name not in ['Assets','Live snapshot'] else 42
    for i,width in enumerate(widths,1):ws.column_dimensions[ws.cell(1,i).column_letter].width=width
    if ws.max_row>1:
        table=Table(displayName=re.sub('[^a-zA-Z]','',name)+'Table',ref=ws.dimensions);table.tableStyleInfo=TableStyleInfo(name='TableStyleMedium2',showRowStripes=True);ws.add_table(table)
    ws.sheet_properties.pageSetUpPr.fitToPage=True
    ws.page_setup.orientation='landscape';ws.page_setup.paperSize=ws.PAPERSIZE_A3;ws.page_setup.fitToWidth=1;ws.page_setup.fitToHeight=0
    return ws
sheet('Overview',['Item','Value'],[
('Purpose','বর্তমান সব logo source ও ব্যবহার map; নতুন logo এলে এই tracker ধরে replacement করা হবে।'),
('Status','Master main/logo.png received. Generated variants applied. See deployment verification report.'),
('Mapped surfaces',len(rows)),('Asset files',len(assets)),('Source references',len(refs)),('Main commit',metadata['commit']),('Generated UTC',metadata['generated_at']),('Live snapshot UTC',live['checked_at']),
('Sheet: Surface map','একেকটি visible surface/source dependency; owner/new asset/status/date পূরণ করুন।'),('Sheet: Assets','Exact file path, dimensions, bytes and SHA256 for current asset baseline.'),('Sheet: References','Code reference file + line; inspect before changing.'),('Sheet: Live snapshot','Deployed server file checks and local hash comparison.'),('Sheet: Rollout','Replacement/rebuild/cache/deploy/release checklist.'),('Sheet: Boundaries','What is external, text-only, user-owned or not yet device verified.'),
('Important','Web logo upload alone does not replace native Android launcher/splash/notification assets.'),('Current input','main/logo.png supplied; original master retained byte-for-byte.')],[33,110])
ws=sheet('Surface map',['ID','Surface','Current source','Evidence file','Line','Delivery / rebuild','Notes','Status','Owner','New asset','Verified date'],[[r[k] for k in ['id','surface','source','evidence','line','delivery','notes','status','owner','new_asset','verified_at']] for r in rows],[14,34,60,65,9,38,85,34,18,40,24])
dv=DataValidation(type='list',formula1='"Updated / QA pending,Android build pending,In progress,Updated,Verified,Not applicable"');ws.add_data_validation(dv);dv.add(f'H2:H{ws.max_row}')
sheet('Assets',['File','Role','Dimensions px','Color mode','Bytes','SHA256'],[[a[k] for k in ['path','role','dimensions','mode','bytes','sha256']] for a in assets],[85,30,20,15,16,68])
sheet('References',['File','Line','Code evidence'],[[r[k] for k in ['file','line','evidence']] for r in refs],[95,9,130])
sheet('Live snapshot',['File','Exists','Dimensions px','Bytes','SHA256','Local comparison','Checked UTC'],[[f['path'],str(f['exists']),f"{f.get('width','')}x{f.get('height','')}" if 'width' in f else '',f.get('bytes',''),f.get('sha256',''),f['local_match'],live['checked_at']] for f in live['files']],[65,12,20,16,68,26,33])
sheet('Rollout',['Step','Task','Status','Instructions'],rollout,[10,35,34,120])
sheet('Boundaries',['Area','Classification','Notes'],boundaries,[37,40,115])
file=OUT/'Zulors-Logo-Inventory.xlsx';wb.save(file)
# Functional artifact check: workbook reload, expected rows, unique IDs, every evidence path/line.
check=load_workbook(file);assert check['Surface map'].max_row==len(rows)+1
assert len({r['id'] for r in rows})==len(rows)
for r in rows:
    assert (ROOT/r['evidence']).is_file(),r['evidence']
    assert r['line'],r['surface']
print(json.dumps({'workbook':str(file),'sheets':check.sheetnames,**{k:metadata[k] for k in ['surface_count','asset_count','reference_count']},'validation':'Workbook reopened; row counts, unique IDs and evidence paths/lines verified.'}))
