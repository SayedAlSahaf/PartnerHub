// Deploy as a separate Apps Script web app with these script properties:
// PH_PARCEL_BRIDGE_TOKEN, STEADFAST_API_KEY, STEADFAST_SECRET_KEY, STEADFAST_API_URL.
function doPost(e) {
  var key = '';
  try {
    var body = e && e.postData && e.postData.contents;
    if (!body || body.length > 16384) return phBridgeResponse_({ok:false, code:'invalid_request'});
    var data = JSON.parse(body);
    var props = PropertiesService.getScriptProperties();
    var secret = props.getProperty('PH_PARCEL_BRIDGE_TOKEN') || '';
    if (secret.length < 32 || !phBridgeTokenMatches_(secret, data && data.token)) {
      return phBridgeResponse_({ok:false, code:'unauthorized'});
    }
    if (data.action === 'test' || data.action === 'tracking') {
      return phBridgeResponse_(phBridgeCourierRead_(props, data));
    }
    if (data.action === 'configure') {
      if (!phBridgeCredential_(data.api_key) || !phBridgeCredential_(data.secret_key)
          || !phBridgeCourierRead_(props, {action:'test'}, data.api_key, data.secret_key).ok) {
        return phBridgeResponse_({ok:false});
      }
      var settingsLock = LockService.getScriptLock();
      settingsLock.waitLock(8000);
      try {
        props.setProperties({STEADFAST_API_KEY:data.api_key, STEADFAST_SECRET_KEY:data.secret_key});
        return phBridgeResponse_({ok:true});
      } finally {
        settingsLock.releaseLock();
      }
    }
    key = data.booking_key;
    if (typeof key !== 'string' || !/^PH-ORDER-[1-9][0-9]{0,18}$/.test(key) || data.invoice !== key) {
      return phBridgeResponse_({ok:false, code:'invalid_reference'});
    }
    var lock = LockService.getScriptLock();
    lock.waitLock(8000);
    try {
      var propertyKey = 'partnerhub:booking:' + key;
      var stored = props.getProperty(propertyKey);
      if (stored) {
        var parcel = JSON.parse(stored).parcel_id;
        return phBridgeResponse_(parcel
          ? {ok:true, booking_key:key, parcel_id:parcel}
          : {ok:false, booking_key:key, code:'check_courier'});
      }
      if (data.status_only === true) return phBridgeResponse_({ok:false, booking_key:key, code:'no_saved_parcel'});
      var amount = String(data.cod_amount);
      if (!phBridgeText_(data.recipient_name,100) || !phBridgeText_(data.recipient_phone,30)
          || !phBridgeText_(data.recipient_address,255) || !/^[0-9]{1,10}(\.[0-9]{1,2})?$/.test(amount)) {
        return phBridgeResponse_({ok:false, booking_key:key, code:'invalid_order'});
      }
      var endpoint = props.getProperty('STEADFAST_API_URL') || '';
      var apiKey = props.getProperty('STEADFAST_API_KEY');
      var secretKey = props.getProperty('STEADFAST_SECRET_KEY');
      if (!/^https:\/\//.test(endpoint) || !apiKey || !secretKey) {
        return phBridgeResponse_({ok:false, booking_key:key, code:'courier_not_configured'});
      }
      // Keep the marker through ambiguous failures. Never blindly submit the same invoice again.
      props.setProperty(propertyKey, JSON.stringify({parcel_id:null}));
      var response = UrlFetchApp.fetch(endpoint,{
        method:'post', contentType:'application/json', muteHttpExceptions:true, followRedirects:false,
        headers:{'Api-Key':apiKey,'Secret-Key':secretKey},
        payload:JSON.stringify({
          invoice:key, recipient_name:data.recipient_name, recipient_phone:data.recipient_phone,
          recipient_address:data.recipient_address, cod_amount:Number(amount)
        })
      });
      var result = JSON.parse(response.getContentText());
      var id = result && result.consignment && result.consignment.consignment_id;
      var validId = (typeof id === 'number' && Number.isSafeInteger(id) && id > 0)
        || (typeof id === 'string' && /^[0-9]{1,100}$/.test(id) && /[1-9]/.test(id));
      if (response.getResponseCode() < 200 || response.getResponseCode() >= 300
          || !result || Number(result.status) !== 200 || !validId) {
        return phBridgeResponse_({ok:false, booking_key:key, code:'check_courier'});
      }
      props.setProperty(propertyKey, JSON.stringify({parcel_id:String(id)}));
      return phBridgeResponse_({ok:true, booking_key:key, parcel_id:String(id)});
    } finally {
      lock.releaseLock();
    }
  } catch (err) {
    return phBridgeResponse_({ok:false, booking_key:key, code:'check_courier'});
  }
}

function phBridgeCourierRead_(props, data, key, secret) {
  key = key || props.getProperty('STEADFAST_API_KEY');
  secret = secret || props.getProperty('STEADFAST_SECRET_KEY');
  if (!key || !secret) return {ok:false};
  var test = data.action === 'test';
  if (!test && (typeof data.parcel_id !== 'string' || !/^[0-9]{1,100}$/.test(data.parcel_id))) return {ok:false};
  var path = test ? 'get_balance' : 'status_by_cid/' + data.parcel_id;
  var response = UrlFetchApp.fetch('https://portal.packzy.com/api/v1/' + path, {
    method:'get', muteHttpExceptions:true, followRedirects:false,
    headers:{'Api-Key':key,'Secret-Key':secret}
  });
  if (response.getResponseCode() !== 200) return {ok:false};
  var result = JSON.parse(response.getContentText());
  if (!result || Number(result.status) !== 200) return {ok:false};
  if (test) return {ok:true};
  return typeof result.delivery_status === 'string'
    ? {ok:true, parcel_id:data.parcel_id, delivery_status:result.delivery_status} : {ok:false};
}

function phBridgeCredential_(value) {
  return typeof value === 'string' && /^[!-~]{1,256}$/.test(value);
}

function phBridgeResponse_(data) {
  return ContentService.createTextOutput(JSON.stringify(data)).setMimeType(ContentService.MimeType.JSON);
}

function phBridgeText_(value, limit) {
  return typeof value === 'string' && value.trim() !== '' && value.length <= limit;
}

function phBridgeTokenMatches_(expected, supplied) {
  if (typeof supplied !== 'string' || supplied.length !== expected.length) return false;
  var difference = 0;
  for (var i = 0; i < expected.length; i++) difference |= expected.charCodeAt(i) ^ supplied.charCodeAt(i);
  return difference === 0;
}

