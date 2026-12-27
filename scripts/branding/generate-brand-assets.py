#!/usr/bin/env python3
"""Deterministic scale/padding only, using main/logo.png. Never redraws the master."""
from pathlib import Path
from PIL import Image, ImageChops, ImageFilter
from collections import deque
import hashlib,json,shutil
ROOT=Path(__file__).resolve().parents[2]
master=ROOT/'main/logo.png'; original=Image.open(master).convert('RGBA');w,h=original.size
assert w==h, 'Master must be square; do not silently crop artwork.'
# Remove only corner-connected green matte, never the yellow card or black Z.
pixels=original.load(); mask=Image.new('L',original.size); m=mask.load(); q=deque([(0,0),(w-1,0),(0,h-1),(w-1,h-1)])
while q:
 x,y=q.popleft()
 if not (0<=x<w and 0<=y<h) or m[x,y]:continue
 r,g,b,a=pixels[x,y]
 if not (r<200 and g>r-15 and g>b+5):continue
 m[x,y]=255
 q.extend(((x-1,y),(x+1,y),(x,y-1),(x,y+1)))
clean=original.copy();cp=clean.load();border=mask.filter(ImageFilter.MaxFilter(3));bp=border.load()
for y in range(h):
 for x in range(w):
  if m[x,y]:cp[x,y]=(0,0,0,0)
  elif bp[x,y]:
   # Antialiased edge decontamination in a one-pixel ring only.
   r,g,b,a=cp[x,y]; bg=(78,110,77); alpha=max(0.0,min(1.0,((r-g)+32)/90))
   if alpha<1:
    if alpha<=0.02:cp[x,y]=(0,0,0,0)
    else:cp[x,y]=tuple(max(0,min(255,round((c-(1-alpha)*bc)/alpha))) for c,bc in zip((r,g,b),bg))+(round(alpha*255),)
outputs=[]
def save(image,path,role):
 p=ROOT/path;p.parent.mkdir(parents=True,exist_ok=True);image.save(p,format='PNG',optimize=True,compress_level=9)
 assert p.stat().st_size<1024*1024,(path,'over admin upload limit')
 outputs.append({'path':path,'size':list(image.size),'bytes':p.stat().st_size,'sha256':hashlib.sha256(p.read_bytes()).hexdigest(),'role':role})
def fitted(size,ratio=.92,source=clean):
 canvas=Image.new('RGBA',(size,size),(0,0,0,0));edge=max(1,round(size*ratio));image=source.resize((edge,edge),Image.Resampling.LANCZOS);canvas.alpha_composite(image,((size-edge)//2,(size-edge)//2));return canvas
save(clean.resize((1024,1024),Image.Resampling.LANCZOS),'branding/source/master-clean.png','Green corner matte removed; artwork colors/geometry retained')
for path in ['branding/source/logo-black.png','branding/source/logo-white.png','public/assets/logos/light.png','public/assets/logos/dark.png']:
 save(fitted(500),path,'Same gold/black original for light and dark themes; transparent 4% margin')
save(fitted(512),'branding/source/favicon-upload.png','Admin-ready favicon input, no crop, below 1 MiB')
save(fitted(512,.66),'branding/source/app-icon-round.png','Full artwork fits within circular mask; no card corner cropping')
for size,path in [(32,'public/assets/logos/favicon.png'),(180,'public/assets/logos/apple-touch-icon.png'),(192,'public/pwa/icons/192x192.png'),(512,'public/pwa/icons/512x512.png')]:save(fitted(size),path,'Full rounded-square artwork; transparent margin, never circle-cropped')
for path in ['branding/source/watermark.png','public/assets/watermarks/default.png']:save(fitted(64),path,'64px full master mark, transparent outer corners')
# Standard native notification small icon: same Z silhouette, white monochrome as required by Android.
z=Image.new('L',(w,h));zp=z.load()
for y in range(h):
 for x in range(w):
  r,g,b,a=pixels[x,y]
  if a and max(r,g,b)<85 and max(r,g,b)-min(r,g,b)<25:zp[x,y]=255
bbox=z.getbbox();assert bbox and bbox[0]>w*.2 and bbox[2]<w*.8,bbox
z=z.crop(bbox);glyph=Image.new('RGBA',z.size,(255,255,255,0));glyph.putalpha(z)
# Preserve glyph aspect ratio, no square distortion.
n=Image.new('RGBA',(96,96));glyph.thumbnail((78,78),Image.Resampling.LANCZOS);n.alpha_composite(glyph,((96-glyph.width)//2,(96-glyph.height)//2))
save(n,'android/LocalAndroidPreview/res/drawable-nodpi/brand_notification.png','White alpha-only Z silhouette derived from master')
for density,scale in [('mdpi',1),('hdpi',1.5),('xhdpi',2),('xxhdpi',3),('xxxhdpi',4)]:
 base='android/LocalAndroidPreview/res/mipmap-'+density+'/'
 save(fitted(round(48*scale),.66),base+'ic_launcher.png','Legacy/round launcher, whole mark inside circular safe area')
 save(fitted(round(108*scale),.42),base+'ic_launcher_foreground.png','Adaptive safe zone: card box 45dp, corners fit 66dp safe circle')
 save(fitted(round(108*scale),.50),base+'ic_splash_foreground.png','Splash mark whole square fits system circular mask')
# Verify complete artwork fits the actual circular mask; do not guess from box size.
for density in ['mdpi','hdpi','xhdpi','xxhdpi','xxxhdpi']:
 for name,safe in [('ic_launcher_foreground.png',66/108),('ic_splash_foreground.png',2/3),('ic_launcher.png',1.0)]:
  image=Image.open(ROOT/'android/LocalAndroidPreview/res'/('mipmap-'+density)/name)
  alpha=image.getchannel('A');ap=alpha.load();size=image.width
  for y in range(size):
   for x in range(size):
    if ap[x,y]>16:
     assert ((x+.5-size/2)**2+(y+.5-size/2)**2)**.5 <= size*safe/2,(density,name,'outside safe mask')
# Public webpush assets must exist; previous referenced files were missing.
save(fitted(192),'public/img/app-icon-192x192.png','Web push default icon, same master')
save(n.resize((72,72),Image.Resampling.LANCZOS),'public/img/badge-72x72.png','Monochrome web push badge from Z')
# Keep /favicon.ico for user agents that probe the conventional path.
p=ROOT/'public/favicon.ico';fitted(64).save(p,format='ICO',sizes=[(16,16),(32,32),(48,48),(64,64)])
manifest=ROOT/'public/pwa/manifest.json';data=json.loads(manifest.read_text())
for icon in data.get('icons',[]):
 path=icon['src'].split('?')[0];asset=ROOT/'public'/path.lstrip('/')
 if asset.is_file():icon['src']=path+'?v='+hashlib.sha256(asset.read_bytes()).hexdigest()
manifest.write_text(json.dumps(data,indent=4)+'\n')
report={'master':'main/logo.png','master_sha256':hashlib.sha256(master.read_bytes()).hexdigest(),'operations':'Corner-connected green matte removal; exact aspect-preserving resizing and padding. Gold/black artwork unchanged. Notification derives white Z alpha silhouette.','outputs':outputs}
(ROOT/'branding/generated-assets.json').write_text(json.dumps(report,indent=2)+'\n')
print(json.dumps({'outputs':len(outputs),'largest_png_bytes':max(x['bytes'] for x in outputs),'master_unchanged':report['master_sha256'],'clean_alpha_bbox':clean.getbbox()}))
