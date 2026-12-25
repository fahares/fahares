#!/usr/bin/env python3
"""How many columns each printed page has, from its image (step 14.832; config/catalogs.php `columns`).

  page_columns.py FILES OUT.tsv     FILES: a text file with one image path a line

A gutter is a strip blank in at least 72% of the page's inked bands, tried at several slants of the page, with text on
both sides. OUT has path, columns (0: too little text, -1: unreadable), the gutters' places and their strength.
Tables, verses and lists of a title and its number read as columns too: take the runs of pages, then see their edges.
"""
import sys,os
import numpy as np
from PIL import Image
from multiprocessing import Pool
def one(path):
    try: im=Image.open(path).convert('L')
    except Exception: return path,-1,'',0
    w,h=im.size; im=im.resize((600,max(1,int(h*600/w))),Image.BILINEAR); a=np.asarray(im); H=a.shape[0]; a=a[int(H*.09):int(H*.93)]
    d=a<min(170,np.median(a)*.72); r=d.mean(0)>.5; r[1:]|=r[:-1].copy(); d=d.copy(); d[:,r]=False; d[:,:12]=False; d[:,-12:]=False
    ink=d.mean(0); xs=np.where(ink>.01)[0]
    if len(xs)<50: return path,0,'',0
    n=30; B=[b.sum(0) for b in np.array_split(d,n)]; use=[(i,b) for i,b in enumerate(B) if b.sum()>.02*600*d.shape[0]/n]
    if len(use)<7: return path,0,'',0
    best=(0,1,'')
    for sl in range(-14,15,2):
        M=np.array([np.roll(b,int(round(sl*(i-n/2)/n)))<=0 for i,b in use]); S=np.array([np.roll(b,int(round(sl*(i-n/2)/n))) for i,b in use]).sum(0)
        x=np.where(S>0.004*d.shape[0])[0]; x0,x1=np.percentile(x,1),np.percentile(x,99); W=x1-x0
        if W<150: continue
        k=7; m=np.array([np.convolve(q,np.ones(k),'same')>=k for q in M]).mean(0)   # a blank strip 7px wide in the same band
        g=[]; i=int(x0+.15*W)
        while i<x0+.85*W:
            if m[i]>=.72:
                j=i
                while j<x1 and m[j]>=.72: j+=1
                c=((i+j)/2-x0)/W
                if g and c-g[-1][0]<.08: g[-1]=((g[-1][0]+c)/2,max(g[-1][1],m[i:j].max()))
                else: g.append((c,m[i:j].max()))
                i=j
            else: i+=1
        cs=[0]+[c for c,_ in g]+[1]; T=S.sum()
        g=[q for t,q in enumerate(g) if S[int(x0+W*cs[t]):int(x0+W*q[0])].sum()>.12*T and S[int(x0+W*q[0]):int(x0+W*cs[t+2])].sum()>.12*T]
        sc=sum(q[1] for q in g)
        if sc>best[0]: best=(sc,len(g)+1,','.join('%.2f'%q[0] for q in g))
    return path,best[1],best[2],round(best[0],2)
if __name__=='__main__':
    files=[l.strip() for l in open(sys.argv[1])]
    with Pool(6) as p, open(sys.argv[2],'w') as o:
        for r in p.imap(one,files,32): print(*r,sep='\t',file=o)
