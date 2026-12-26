function esc(x){return String(x).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;')}
function excelFile(tabs){
 const enc=new TextEncoder(),parts=[],central=[]
 let off=0
 function header(n,fields){const a=new Uint8Array(n),dv=new DataView(a.buffer);for(const [i,x,b] of fields)if(b===4)dv.setUint32(i,x,true);else dv.setUint16(i,x,true);return a}
 const table=Array.from({length:256},(_,x)=>{for(let i=0;i<8;i++)x=(x>>>1)^((x&1)?0xedb88320:0);return x})
 function file(name,raw){
 const f=enc.encode(name),v=enc.encode('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'+raw)
 let crc=-1;for(const c of v)crc=(crc>>>8)^table[(crc^c)&255];crc=~crc
 const meta=[[4,20],[12,33],[14,crc,4],[18,v.length,4],[22,v.length,4],[26,f.length]]
 parts.push(header(30,[[0,0x04034b50,4],...meta]),f,v)
 central.push(header(46,[[0,0x02014b50,4],[4,20],...meta.map(([i,x,b])=>[i+2,x,b]),[42,off,4]]),f)
 off+=30+f.length+v.length
 }
 const ns='http://schemas.openxmlformats.org/',main=ns+'spreadsheetml/2006/main',rel=ns+'officeDocument/2006/relationships',type='application/vnd.openxmlformats-officedocument.spreadsheetml.'
 const links=ar=>'<Relationships xmlns="'+ns+'package/2006/relationships">'+ar.map(([k,t],j)=>'<Relationship Id="rId'+(j+1)+'" Type="'+rel+'/'+k+'" Target="'+t+'"/>').join('')+'</Relationships>'
 const sheets=tabs.map((_,i)=>'worksheets/sheet'+(i+1)+'.xml')
 file('_rels/.rels',links([['officeDocument','xl/workbook.xml']]))
 file('xl/_rels/workbook.xml.rels',links([...sheets.map(x=>['worksheet',x]),['styles','styles.xml']]))
 file('[Content_Types].xml','<Types xmlns="'+ns+'package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'+[['workbook.xml','sheet.main'],['styles.xml','styles'],...sheets.map(x=>[x,'worksheet'])].map(([f,t])=>'<Override PartName="/xl/'+f+'" ContentType="'+type+t+'+xml"/>').join('')+'</Types>')
 file('xl/workbook.xml','<workbook xmlns="'+main+'" xmlns:r="'+rel+'"><sheets>'+tabs.map(([n],j)=>'<sheet name="'+esc(n)+'" sheetId="'+(j+1)+'" r:id="rId'+(j+1)+'"/>').join('')+'</sheets></workbook>')
 file('xl/styles.xml','<styleSheet xmlns="'+main+'"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF105445"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFill="1" applyFont="1"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>')
 tabs.forEach(([,rows],j)=>{
 const h=rows[0],letter=i=>String.fromCharCode(65+i),clean=x=>esc(String(x??'').replace(/[\x00-\x08\x0b\x0c\x0e-\x1f]/g,'').slice(0,32767))
 const cols=h.map((t,i)=>'<col min="'+(i+1)+'" max="'+(i+1)+'" width="'+Math.min(54,Math.max(15,...rows.slice(0,300).map(r=>String(r[i]??'').length+4)))+'" customWidth="1"/>').join('')
 const body=rows.map((r,k)=>'<row r="'+(k+1)+'" ht="'+(k?19:25)+'" customHeight="1">'+r.map((v,i)=>'<c r="'+letter(i)+(k+1)+'" s="'+(!k?1:typeof v==='number'&&/BDT|cost|price|fee|discount|delivery/i.test(h[i])?2:0)+'" '+(typeof v==='number'?'t="n"><v>'+v+'</v>':'t="inlineStr"><is><t xml:space="preserve">'+clean(v)+'</t></is>')+'</c>').join('')+'</row>').join('')
 file('xl/'+sheets[j],'<worksheet xmlns="'+main+'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'+cols+'</cols><sheetData>'+body+'</sheetData><autoFilter ref="A1:'+letter(h.length-1)+rows.length+'"/></worksheet>')
 })
 const count=central.length/2
 return new Blob([...parts,...central,header(22,[[0,0x06054b50,4],[8,count],[10,count],[12,central.reduce((n,a)=>n+a.length,0),4],[16,off,4]])],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'})
}
document.querySelector('#export')?.addEventListener('click',()=>{
 let rows=Array.from(document.querySelectorAll('#contacts tr'),r=>Array.from(r.cells,c=>c.innerText));
 let a=document.createElement('a');a.href=URL.createObjectURL(excelFile([['Customers',rows]]));a.download='HushMan-customers.xlsx';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000)
})
