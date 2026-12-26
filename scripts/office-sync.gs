function syncOffice(){
 const p=PropertiesService.getScriptProperties()
 const url=p.getProperty('PH_BASE_URL')
 if(!/^https:\/\//.test(url))throw Error('Use HTTPS')
 const rows=JSON.parse(UrlFetchApp.fetch(url+'/api/office.php?op=sheet',{followRedirects:false,headers:{Authorization:'Bearer '+p.getProperty('PH_SHEET_TOKEN')}}).getContentText())
 if(!Array.isArray(rows))throw Error('Invalid export')
 const book=SpreadsheetApp.getActiveSpreadsheet()
 const tab=book.getSheetByName('PartnerHub orders')||book.insertSheet('PartnerHub orders')
 const values=[['Reference','Channel','Created','COD','State','Parcel','Tracking','Settled'],...rows.map(row=>row.map(x=>typeof x==='string'&&/^[=+@-]/.test(x)?"'"+x:x))]
 const old=tab.getLastRow()
 tab.getRange(1,1,values.length,8).setValues(values)
 if(old>values.length)tab.getRange(values.length+1,1,old-values.length,8).clearContent()
}
