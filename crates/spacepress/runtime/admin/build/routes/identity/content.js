import '__i18n__';
var ne=Object.create;var M=Object.defineProperty;var ae=Object.getOwnPropertyDescriptor;var re=Object.getOwnPropertyNames;var ie=Object.getPrototypeOf,de=Object.prototype.hasOwnProperty;var N=(s,a)=>()=>(a||s((a={exports:{}}).exports,a),a.exports);var oe=(s,a,o,m)=>{if(a&&typeof a=="object"||typeof a=="function")for(let b of re(a))!de.call(s,b)&&b!==o&&M(s,b,{get:()=>a[b],enumerable:!(m=ae(a,b))||m.enumerable});return s};var h=(s,a,o)=>(o=s!=null?ne(ie(s)):{},oe(a||!s||!s.__esModule?M(o,"default",{value:s,enumerable:!0}):o,s));var G=N((ue,U)=>{"use strict";U.exports=window.React});var Y=N((ye,$)=>{"use strict";$.exports=window.wp.apiFetch});var q=N((be,F)=>{"use strict";F.exports=window.wp.components});var W=N((ge,J)=>{"use strict";J.exports=window.wp.i18n});var I=N((he,X)=>{"use strict";X.exports=window.ReactJSXRuntime});var l=h(G()),Q=h(Y()),c=h(q()),t=h(W());import{Page as pe}from"@spacepress-admin/admin-toolkit";if(!document.head.querySelector("style[data-wp-hash='03d9f169e0']")){let s=document.createElement("style");s.setAttribute("data-wp-hash","03d9f169e0"),s.appendChild(document.createTextNode(`.sp-identity-tabs {
  border-bottom: 1px solid var(--wpds-color-stroke-surface-neutral-weak);
  align-items: center;
  gap: 4px;
  padding: 0 24px;
  display: flex;
  overflow-x: auto;
}

.sp-identity-tab {
  appearance: none;
  white-space: nowrap;
  color: var(--wpds-color-foreground-content-neutral-weak);
  cursor: pointer;
  background: none;
  border: none;
  border-bottom: 2px solid #0000;
  padding: 10px 12px;
  font-size: 13px;
  font-weight: 500;
}

.sp-identity-tab:hover {
  color: var(--wpds-color-foreground-content-neutral);
}

.sp-identity-tab.is-active {
  color: var(--wpds-color-foreground-content-neutral);
  border-bottom-color: var(--wpds-color-foreground-interactive-brand);
}

.sp-identity-body {
  flex-direction: column;
  gap: 16px;
  display: flex;
}

.sp-identity-toolbar {
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  display: flex;
}

.sp-identity-card {
  border: 1px solid var(--wpds-color-stroke-surface-neutral);
  border-radius: var(--wpds-border-radius-lg);
  background: var(--wpds-color-background-surface-neutral-strong);
  flex-direction: column;
  gap: 12px;
  padding: 16px 20px;
  display: flex;
}

.sp-identity-card h3 {
  margin: 0;
  font-size: 15px;
}

.sp-identity-table-wrap {
  border: 1px solid var(--wpds-color-stroke-surface-neutral);
  border-radius: var(--wpds-border-radius-lg);
  background: var(--wpds-color-background-surface-neutral-strong);
  overflow-x: auto;
}

.sp-identity-table {
  border-collapse: collapse;
  width: 100%;
  font-size: 13px;
}

.sp-identity-table th, .sp-identity-table td {
  text-align: left;
  border-bottom: 1px solid var(--wpds-color-stroke-surface-neutral-weak);
  vertical-align: middle;
  padding: 10px 14px;
}

.sp-identity-table th {
  color: var(--wpds-color-foreground-content-neutral-weak);
  background: var(--wpds-color-background-surface-neutral-weak);
  font-size: 12px;
  font-weight: 600;
}

.sp-identity-table tr:last-child td {
  border-bottom: none;
}

.sp-identity-badge {
  border-radius: var(--wpds-border-radius-sm);
  background: var(--wpds-color-background-surface-neutral-weak);
  color: var(--wpds-color-foreground-content-neutral);
  align-items: center;
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 500;
  display: inline-flex;
}

.sp-identity-badge.is-success {
  background: var(--wpds-color-background-surface-success-weak);
  color: var(--wpds-color-foreground-content-success);
}

.sp-identity-badge.is-warning {
  background: var(--wpds-color-background-surface-warning-weak);
  color: var(--wpds-color-foreground-content-warning);
}

.sp-identity-badge.is-error {
  background: var(--wpds-color-background-surface-error-weak);
  color: var(--wpds-color-foreground-content-error);
}

.sp-identity-form-grid {
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  align-items: end;
  gap: 12px;
  display: grid;
}

.sp-identity-muted {
  color: var(--wpds-color-foreground-content-neutral-weak);
}

.sp-identity-loading {
  color: var(--wpds-color-foreground-content-neutral-weak);
  align-items: center;
  gap: 8px;
  padding: 24px 0;
  display: flex;
}

.sp-identity-code {
  word-break: break-all;
  font-family: monospace;
  font-size: 12px;
}
`)),document.head.appendChild(s)}var e=h(I()),ce=[{key:"people",label:(0,t.__)("People","spacepress-admin")},{key:"organizations",label:(0,t.__)("Organizations","spacepress-admin")},{key:"applications",label:(0,t.__)("Applications","spacepress-admin")},{key:"sessions",label:(0,t.__)("Sessions","spacepress-admin")},{key:"authentication",label:(0,t.__)("Authentication","spacepress-admin")},{key:"security-events",label:(0,t.__)("Security Events","spacepress-admin")}];function H(s){if(s&&typeof s=="object"){let a=s;if(a.error&&typeof a.error=="object"&&"message"in a.error)return String(a.error.message);if("message"in a)return String(a.message)}return(0,t.__)("Unable to complete request.","spacepress-admin")}function A(s){if(s==null||s==="")return"\u2014";let a=typeof s=="number"?s:Number(s),o=!Number.isNaN(a)&&a>1e9?new Date(a>1e12?a:a*1e3):new Date(String(s));return Number.isNaN(o.getTime())?String(s):new Intl.DateTimeFormat(void 0,{dateStyle:"medium",timeStyle:"short"}).format(o)}async function w(s,a="GET",o){let m=await(0,Q.default)({path:`/spacepress-identity/v1/admin/${s}`,method:a,data:o});return m&&typeof m=="object"&&"data"in m?m.data:m}function le(){let s="ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-",a="";for(let o=0;o<24;o++)a+=s[Math.floor(Math.random()*s.length)];return a}function E(){let[s,a]=(0,l.useState)("people"),[o,m]=(0,l.useState)(null),[b,T]=(0,l.useState)(!0),[f,C]=(0,l.useState)(!1),[D,k]=(0,l.useState)(""),[O,R]=(0,l.useState)(""),[V,Z]=(0,l.useState)(0),[S,P]=(0,l.useState)(""),[x,z]=(0,l.useState)(""),[_,B]=(0,l.useState)(""),[K,L]=(0,l.useState)(null),j=(0,l.useCallback)(()=>Z(i=>i+1),[]);(0,l.useEffect)(()=>{let i=!0;return T(!0),k(""),m(u=>u?.tab===s?u:null),w(s).then(u=>{i&&(m({tab:s,value:u}),T(!1))}).catch(u=>{i&&(m(null),k(H(u)),T(!1))}),()=>{i=!1}},[s,V]);let v=async(i,u)=>{C(!0),k(""),R("");try{await i(),R(u),j()}catch(r){k(H(r))}finally{C(!1)}},ee=()=>{if(b)return(0,e.jsxs)("div",{className:"sp-identity-loading",children:[(0,e.jsx)(c.Spinner,{}),(0,e.jsx)("span",{children:(0,t.__)("Loading\u2026","spacepress-admin")})]});if(!o||o.tab!==s)return null;let i=o.value;if(s==="people"){let r=Array.isArray(i)?i:[];return(0,e.jsx)("div",{className:"sp-identity-table-wrap",children:(0,e.jsxs)("table",{className:"sp-identity-table",children:[(0,e.jsx)("thead",{children:(0,e.jsxs)("tr",{children:[(0,e.jsx)("th",{children:(0,t.__)("Person","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Email","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Status","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("MFA","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Actions","spacepress-admin")})]})}),(0,e.jsx)("tbody",{children:r.length===0?(0,e.jsx)("tr",{children:(0,e.jsx)("td",{colSpan:5,className:"sp-identity-muted",children:(0,t.__)("No accounts found.","spacepress-admin")})}):r.map(n=>{let d=String(n.id??n.wp_user_id??""),p=n.status==="suspended"||n.suspended===!0;return(0,e.jsxs)("tr",{children:[(0,e.jsx)("td",{children:(0,e.jsx)("strong",{children:String(n.display_name??n.name??`#${d}`)})}),(0,e.jsx)("td",{children:String(n.email??"\u2014")}),(0,e.jsx)("td",{children:(0,e.jsx)("span",{className:`sp-identity-badge ${p?"is-error":"is-success"}`,children:String(n.status??(p?"suspended":"active"))})}),(0,e.jsx)("td",{children:(0,e.jsx)("span",{className:`sp-identity-badge ${n.mfa_enabled?"is-success":""}`,children:n.mfa_enabled?(0,t.__)("Enabled","spacepress-admin"):(0,t.__)("Off","spacepress-admin")})}),(0,e.jsx)("td",{children:(0,e.jsx)(c.Button,{variant:"secondary",size:"small",disabled:f,onClick:()=>void v(()=>w("people/suspend","POST",{id:d,suspended:!p}),p?(0,t.__)("Account reactivated.","spacepress-admin"):(0,t.__)("Account suspended.","spacepress-admin")),children:p?(0,t.__)("Reactivate","spacepress-admin"):(0,t.__)("Suspend","spacepress-admin")})})]},d)})})]})})}if(s==="organizations"){let r=Array.isArray(i)?i:[];return(0,e.jsx)("div",{className:"sp-identity-table-wrap",children:(0,e.jsxs)("table",{className:"sp-identity-table",children:[(0,e.jsx)("thead",{children:(0,e.jsxs)("tr",{children:[(0,e.jsx)("th",{children:(0,t.__)("Name","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Slug","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Created","spacepress-admin")})]})}),(0,e.jsx)("tbody",{children:r.length===0?(0,e.jsx)("tr",{children:(0,e.jsx)("td",{colSpan:3,className:"sp-identity-muted",children:(0,t.__)("No organizations yet.","spacepress-admin")})}):r.map((n,d)=>(0,e.jsxs)("tr",{children:[(0,e.jsx)("td",{children:(0,e.jsx)("strong",{children:String(n.name??"\u2014")})}),(0,e.jsx)("td",{className:"sp-identity-code",children:String(n.slug??n.id??"\u2014")}),(0,e.jsx)("td",{children:A(n.created_at)})]},String(n.id??d)))})]})})}if(s==="applications"){let r=Array.isArray(i)?i:[];return(0,e.jsxs)(e.Fragment,{children:[(0,e.jsxs)("form",{className:"sp-identity-card",onSubmit:n=>{n.preventDefault(),!(!S.trim()||!x.trim()||!_.trim())&&v(async()=>{let d=await w("applications","POST",{name:S.trim(),redirect_uri:x.trim(),origin:_.trim(),idempotency_key:le()});d&&typeof d.client_secret=="string"&&L(d.client_secret),P(""),z(""),B("")},(0,t.__)("OAuth application registered.","spacepress-admin"))},children:[(0,e.jsx)("h3",{children:(0,t.__)("Register OAuth Application","spacepress-admin")}),(0,e.jsxs)("div",{className:"sp-identity-form-grid",children:[(0,e.jsx)(c.TextControl,{label:(0,t.__)("Name","spacepress-admin"),value:S,onChange:P,placeholder:"My Client App"}),(0,e.jsx)(c.TextControl,{label:(0,t.__)("Redirect URI","spacepress-admin"),value:x,onChange:z,placeholder:"https://app.example.com/callback"}),(0,e.jsx)(c.TextControl,{label:(0,t.__)("Allowed Origin","spacepress-admin"),value:_,onChange:B,placeholder:"https://app.example.com"}),(0,e.jsx)(c.Button,{type:"submit",variant:"primary",disabled:f||!S.trim()||!x.trim()||!_.trim(),children:(0,t.__)("Add Application","spacepress-admin")})]}),K&&(0,e.jsxs)(c.Notice,{status:"warning",isDismissible:!0,onRemove:()=>L(null),children:[(0,e.jsx)("strong",{children:(0,t.__)("Client secret (shown once):","spacepress-admin")})," ",(0,e.jsx)("code",{className:"sp-identity-code",children:K})]})]}),(0,e.jsx)("div",{className:"sp-identity-table-wrap",children:(0,e.jsxs)("table",{className:"sp-identity-table",children:[(0,e.jsx)("thead",{children:(0,e.jsxs)("tr",{children:[(0,e.jsx)("th",{children:(0,t.__)("Name","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Client ID","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Origin","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Status","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Actions","spacepress-admin")})]})}),(0,e.jsx)("tbody",{children:r.length===0?(0,e.jsx)("tr",{children:(0,e.jsx)("td",{colSpan:5,className:"sp-identity-muted",children:(0,t.__)("No OAuth applications registered.","spacepress-admin")})}):r.map(n=>{let d=String(n.id??""),p=n.enabled===!0||n.enabled===1||n.enabled==="1";return(0,e.jsxs)("tr",{children:[(0,e.jsx)("td",{children:(0,e.jsx)("strong",{children:String(n.name??"\u2014")})}),(0,e.jsx)("td",{className:"sp-identity-code",children:d}),(0,e.jsx)("td",{className:"sp-identity-code",children:String(n.origin??"\u2014")}),(0,e.jsx)("td",{children:(0,e.jsx)("span",{className:`sp-identity-badge ${p?"is-success":"is-warning"}`,children:p?(0,t.__)("Enabled","spacepress-admin"):(0,t.__)("Disabled","spacepress-admin")})}),(0,e.jsx)("td",{children:(0,e.jsx)(c.Button,{variant:"secondary",size:"small",disabled:f,onClick:()=>void v(()=>w("applications/status","POST",{id:d,enabled:!p}),p?(0,t.__)("Application disabled.","spacepress-admin"):(0,t.__)("Application enabled.","spacepress-admin")),children:p?(0,t.__)("Disable","spacepress-admin"):(0,t.__)("Enable","spacepress-admin")})})]},d)})})]})})]})}if(s==="sessions"){let r=Array.isArray(i)?i:[];return(0,e.jsx)("div",{className:"sp-identity-table-wrap",children:(0,e.jsxs)("table",{className:"sp-identity-table",children:[(0,e.jsx)("thead",{children:(0,e.jsxs)("tr",{children:[(0,e.jsx)("th",{children:(0,t.__)("Session","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("User ID","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Created","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Expires","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Status","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Actions","spacepress-admin")})]})}),(0,e.jsx)("tbody",{children:r.length===0?(0,e.jsx)("tr",{children:(0,e.jsx)("td",{colSpan:6,className:"sp-identity-muted",children:(0,t.__)("No sessions recorded.","spacepress-admin")})}):r.map(n=>{let d=String(n.id??""),p=String(n.wp_user_id??""),g=!!n.revoked_at;return(0,e.jsxs)("tr",{children:[(0,e.jsx)("td",{children:(0,e.jsx)("strong",{children:String(n.label||d.slice(0,12))})}),(0,e.jsxs)("td",{children:["#",p]}),(0,e.jsx)("td",{children:A(n.created_at)}),(0,e.jsx)("td",{children:A(n.expires_at)}),(0,e.jsx)("td",{children:(0,e.jsx)("span",{className:`sp-identity-badge ${g?"is-error":"is-success"}`,children:g?(0,t.__)("Revoked","spacepress-admin"):(0,t.__)("Active","spacepress-admin")})}),(0,e.jsx)("td",{children:!g&&(0,e.jsx)(c.Button,{variant:"secondary",size:"small",isDestructive:!0,disabled:f,onClick:()=>void v(()=>w("sessions/revoke","POST",{user_id:p,id:d}),(0,t.__)("Session revoked.","spacepress-admin")),children:(0,t.__)("Revoke","spacepress-admin")})})]},d)})})]})})}if(s==="authentication"){let r=i&&typeof i=="object"?i:{},n=Array.isArray(r.providers)?r.providers.map(String):[],d=r.callbacks&&typeof r.callbacks=="object"?r.callbacks:{},p=r.keys&&typeof r.keys=="object"?r.keys:{},g=Array.isArray(p.keys)?p.keys:[];return(0,e.jsxs)(e.Fragment,{children:[(0,e.jsxs)("div",{className:"sp-identity-card",children:[(0,e.jsx)("h3",{children:(0,t.__)("Sign-in Providers","spacepress-admin")}),n.length===0?(0,e.jsx)("p",{className:"sp-identity-muted",children:(0,t.__)("Email & password sign-in active. No external OAuth providers configured.","spacepress-admin")}):(0,e.jsxs)("table",{className:"sp-identity-table",children:[(0,e.jsx)("thead",{children:(0,e.jsxs)("tr",{children:[(0,e.jsx)("th",{children:(0,t.__)("Provider","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Redirect URI","spacepress-admin")})]})}),(0,e.jsx)("tbody",{children:n.map(y=>(0,e.jsxs)("tr",{children:[(0,e.jsx)("td",{children:(0,e.jsx)("span",{className:"sp-identity-badge is-success",children:y})}),(0,e.jsx)("td",{className:"sp-identity-code",children:String(d[y]??"\u2014")})]},y))})]}),(0,e.jsx)("p",{className:"sp-identity-muted",children:(0,t.__)("Add Google with SP_IDENTITY_GOOGLE_CLIENT_ID and SP_IDENTITY_GOOGLE_CLIENT_SECRET, or an OpenID Connect provider with discovery and a UserInfo endpoint (Okta, Auth0, Microsoft Entra ID, Keycloak) with SP_IDENTITY_OIDC_ISSUER, SP_IDENTITY_OIDC_CLIENT_ID, SP_IDENTITY_OIDC_CLIENT_SECRET and SP_IDENTITY_OIDC_NAME. Register the redirect URI shown with the provider.","spacepress-admin")})]}),(0,e.jsxs)("div",{className:"sp-identity-card",children:[(0,e.jsxs)("div",{className:"sp-identity-toolbar",children:[(0,e.jsx)("h3",{children:(0,t.__)("Signing Keys (JWKS)","spacepress-admin")}),(0,e.jsx)(c.Button,{variant:"secondary",disabled:f,onClick:()=>void v(()=>w("keys/rotate","POST"),(0,t.__)("Signing keys rotated.","spacepress-admin")),children:(0,t.__)("Rotate Keys","spacepress-admin")})]}),(0,e.jsxs)("p",{className:"sp-identity-muted",children:[g.length," ",(0,t.__)("active signing key(s).","spacepress-admin")]}),g.map((y,se)=>(0,e.jsxs)("div",{className:"sp-identity-code",children:["kid: ",String(y.kid??"\u2014")," (",String(y.alg??y.kty??""),")"]},String(y.kid??se)))]})]})}let u=Array.isArray(i)?i:[];return(0,e.jsx)("div",{className:"sp-identity-table-wrap",children:(0,e.jsxs)("table",{className:"sp-identity-table",children:[(0,e.jsx)("thead",{children:(0,e.jsxs)("tr",{children:[(0,e.jsx)("th",{children:(0,t.__)("Event","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("User ID","spacepress-admin")}),(0,e.jsx)("th",{children:(0,t.__)("Time","spacepress-admin")})]})}),(0,e.jsx)("tbody",{children:u.length===0?(0,e.jsx)("tr",{children:(0,e.jsx)("td",{colSpan:3,className:"sp-identity-muted",children:(0,t.__)("No security events recorded.","spacepress-admin")})}):u.map((r,n)=>(0,e.jsxs)("tr",{children:[(0,e.jsx)("td",{className:"sp-identity-code",children:String(r.kind??r.event??r.type??"\u2014")}),(0,e.jsx)("td",{children:r.wp_user_id?`#${String(r.wp_user_id)}`:"\u2014"}),(0,e.jsx)("td",{children:A(r.created_at??r.occurred_at)})]},String(r.id??n)))})]})})},te=(0,e.jsx)("div",{className:"sp-identity-tabs",role:"tablist",children:ce.map(i=>(0,e.jsx)("button",{type:"button",role:"tab","aria-selected":s===i.key,className:`sp-identity-tab${s===i.key?" is-active":""}`,onClick:()=>a(i.key),children:i.label},i.key))});return(0,e.jsx)(pe,{title:(0,t.__)("Identity & Auth","spacepress-admin"),subTitle:(0,t.__)("Accounts, organizations, OAuth applications, sessions, and security logs.","spacepress-admin"),tabs:te,actions:(0,e.jsx)(c.Button,{variant:"secondary",size:"compact",onClick:j,children:(0,t.__)("Refresh","spacepress-admin")}),children:(0,e.jsxs)("div",{className:"sp-identity-body",children:[D&&(0,e.jsx)(c.Notice,{status:"error",isDismissible:!0,onRemove:()=>k(""),children:D}),O&&(0,e.jsx)(c.Notice,{status:"success",isDismissible:!0,onRemove:()=>R(""),children:O}),ee()]})})}var Ne=E,Se=void 0,xe="/identity";export{Se as inspector,xe as path,Ne as stage};
