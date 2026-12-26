// Pure local parser. One message -> one draft, never a courier request.
function readOrder(raw,catalog){
 const digits=x=>x.replace(/[০-৯]/g,c=>'০১২৩৪৫৬৭৮৯'.indexOf(c))
 const text=digits(raw).replace(/[\u200b-\u200f\ufeff]/g,'').replace(/https?:\/\/\S+/gi,' ').replace(/[✅☑✔️]/gu,' ').replace(/^\s*\d{1,2}[).]\s*/,'').replace(/\r/g,'')
 .split('\n').map(x=>x.trim()).filter(x=>x&&!/^(?:(?:Sun|Mon|Tue|Wed|Thu|Fri|Sat)\s+)?\d{1,2}:\d{2}(?:\s*[AP]M)?$|^Edited$|^.*replied to .*$/i.test(x)).join('\n').replace(/^(?:(?:Jisan|Nafiul Sarkar|Sayed AL)\s*·?[ \t]*\n)+/i,'')
 const phones=[],warnings=[]
 let cleaned=text.replace(/(?<!\d)(?:\+?(?:00)?88[ -]?)?01[3-9](?:[ -]?\d){8}(?!\d)/g,v=>{phones.push(v.replace(/\D/g,'').slice(-11));return '\n'})
 .replace(/(?:\+?88)?01\d{7,12}/g,'\n')
 if(new Set(phones).size>1)warnings.push('Using the first mobile. Confirm the recipient.')
 if(!phones.length)warnings.push('Check mobile length and type the correct 11 digits.')
 const moneyLabel=/(?:\b(?:grand\s*total|total(?:\s*(?:amount|price))?|cod(?:\s*amount)?|to collect)\b|টোটাল(?:\s*প্রাইস)?|সর্বমোট|মোট(?:\s*টাকা)?|সিওডি)\s*[:ঃ=৳-]*\s*/gi
 const marks=[...cleaned.matchAll(moneyLabel)]
 if((new Set(phones).size>1||marks.length>2)&&marks.length>1)return {error:'Multiple orders detected. Paste one customer order at a time.'}
 const pricePart=marks.length?cleaned.slice(marks[marks.length-1].index+marks[marks.length-1][0].length).split(/confirmed|order confirm|অর্ডার কনফার্ম|size|সাইজ/i)[0].replace(/(\d),(?=\d{3}\b)/g,'$1'):''
 const equations=[...pricePart.matchAll(/=\s*(?:tk\.?|৳)?\s*(\d{1,7}(?:\.\d{1,2})?)(?!\d)/gi)]
 const num=pricePart.match(/\d{1,7}(?:\.\d{1,2})?/)?.[0]
 let cod=equations.length?Number(equations.at(-1)[1]):num?Number(num):''
 const plus=pricePart.match(/(\d+)\s*\+\s*(?:ডেলিভারি চার্জ|delivery(?: charge)?)?\s*(\d+)/i)
 if(plus&&!equations.length)cod=+plus[1]+ +plus[2]
 else if(!equations.length&&num&&/\+\s*(?:delivery|ডেলিভারি)\s*(?:charge|চার্জ)?\s*$/i.test(pricePart.trim())){
 if(/(?:জেলা\s*[:ঃ-]?\s*ঢাকা|district\s*[:\-]?\s*dhaka|^Dhaka\b)/im.test(cleaned))cod+=80
 else if(/(?:জেলা\s*[:ঃ-]?\s*[^\s\d]|district\s*[:\-]?\s*[a-z])/i.test(cleaned))cod+=120
 else cod=''
 }
 if(plus&&equations.length&&+plus[1]+ +plus[2]!==cod)warnings.push('Amounts differ. Using the written final COD ৳'+cod+'.')
 if(!equations.length&&/\d\s*[*×]/.test(pricePart))cod=''
 if(cod==='')warnings.push('Enter final COD including delivery.')
 const before=cleaned.slice(0,marks[0]?.index??cleaned.length)
 const productPattern=/(?:\b(?:size|colou?r|qty|saga(?:land|lnad|kand|landd)?|madrid|henley|black|white|coffee?|m[ae]r+o+n)\b|সাইজ|কালার|সাদা|কালো)/i
 const start=before.search(productPattern)
 let contact=before.slice(0,start<0?before.length:start)
 const productText=(start<0?'':before.slice(start))+' '+(cleaned.match(/\b(?:XXL|XL|L|M|S)\s*size\b/i)?.[0]||'')
 const addrKey=/(?:ঠিকানা|জেলা|থানা|গ্রাম|উপজেলা|এলাকা|বাসা|রোড|মহল্লা|বিভাগ|\b(?:address|district|thana|village|area|upazila|road|house|dhaka)\b)/i
 contact=contact.replace(/(?:মোবাইল নম্বর|মোবাইল|নাম্বার|নামবার|ফোন|নম্বর(?=\s*[:ঃ-]|[ \t]*$)|\b(?:phone|mobile|number|contact|tel)\b)\s*(?:no\.?)?\s*[:ঃ-]*/gi,'\n')
 .replace(/(?:customer\s+name|\bname\b|নাম(?=\s|[:ঃ-]))[ \t]*[:ঃ-]?[ \t]*/gi,'\n@')
 .replace(/[ \t]+(?=(?:জেলা|থানা|গ্রাম|উপজেলা|এলাকা|ঠিকানা|বিভাগ|\b(?:address|district|thana|village|area|upazila|dhaka)\b)(?=[\s:ঃ-]))/gi,'\n')
 const lines=contact.split('\n').map(x=>x.trim().replace(/^[,·\s]+|[,·\s]+$/g,'')).filter(Boolean)
 const named=lines.find(l=>l.startsWith('@'))
 const name=(named||lines.find(l=>!addrKey.test(l)&&!/^[-:ঃ\d\s]+$/.test(l))||'').replace(/^@/,'').trim()
 const address=[...new Set(lines.filter(l=>!l.startsWith('@')&&l!==name)
 .map(l=>l.replace(/^(?:ঠিকানা|(?:full\s+)?address)\s*[:ঃ-]?\s*/i,'').replace(/^(জেলা|থানা|গ্রাম|এলাকা|উপজেলা)\s*[:ঃ-]\s*/,'$1 ').replace(/\s+/g,' ').trim())
 .filter(l=>l&&!/^(?:থানা|গ্রাম|জেলা|এলাকা|[-:ঃ\d\s]+)$/.test(l)))].join(', ')
 if(!address||!name)warnings.push('Check customer name and address.')
 const sizeList=[...productText.matchAll(/\b(XXL|XL|L|M|S)\b|এক্সএল|এম|এল/gi)].map(m=>({'এম':'M','এল':'L','এক্সএল':'XL'}[m[0]]||m[0].toUpperCase()))
 const clean=t=>t.toLowerCase().replace(/সাদা/g,' white ').replace(/কালো/g,' black ').replace(/coffe+|কফি/g,' coffee ').replace(/m[ae]r+o+n|মেরুন/g,' maroon ').replace(/saga(?:landd?|lnad|kand)?/g,' sagaland ').replace(/madrid/g,' madrid ').replace(/[^a-z0-9]+/g,' ').trim()
 const words=clean(productText).split(' '),colors=words.filter(w=>['black','white','coffee','maroon'].includes(w)),brands=words.filter(w=>['sagaland','madrid','henley'].includes(w))
 const items=(colors.length?colors:['']).map((color,i)=>{
 const brand=brands[i]||brands[0]
 const matches=catalog.filter(n=>{
 const z=clean(n).split(' ')
 return brand?z.includes(brand)&&(!color||z.includes(color)):!color&&clean(n).length>2&&clean(productText).includes(clean(n))
 })
 const size=sizeList[i]||sizeList[0]||''
 return {product:matches.length===1?matches[0]:'',hint:[brand,color].filter(Boolean).join(' '),size,qty:colors.length<=1?+(productText.match(/(\d+)\s*(?:pcs|পিস)/i)?.[1]||pricePart.match(/(\d+)\s*[×*]/)?.[1]||1):1}
 })
 if(items.some(i=>!i.product||!i.size))warnings.push('Select missing product or size before booking.')
 return {name,address,phone:phones[0]||'',cod,items,warnings}
}

