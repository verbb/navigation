import{c as e,d as t,l,t as r,u}from"./Field-B62D2BwS.js";import{B as a,H as o,Q as s,U as c,V as n,W as f,Y as d,i,q as p}from"./pk-state-panel-cNYYtD_p-BJI04pci.js";import"./pk-checkbox-zI9isaFv-BTaJritd.js";import{t as m}from"./useEngineField-xeS39eN0.js";var h=t(),g=s(u(),1),_=d`
    @layer pk-component {
        :host {
            display: block;
            font-family: var(--pk-font-family);
            font-size: var(--pk-font-size-sm);
            line-height: var(--pk-line-height);
        }

        :host([disabled]) {
            cursor: not-allowed;
            opacity: 0.5;
        }

        .options {
            display: flex;
            flex-direction: column;
            gap: var(--pk-checkbox-select-gap, 0);
        }

        .options--horizontal {
            flex-direction: row;
            flex-wrap: wrap;
            align-items: center;
            gap: var(--pk-checkbox-select-gap, 0);
        }

        ::slotted(pk-checkbox),
        pk-checkbox {
            display: block;
        }

        .options--horizontal pk-checkbox.all-option {
            width: 100%;
        }
    }
`,v={fromAttribute(e){if(!e)return[];try{let t=JSON.parse(e);return Array.isArray(t)?t.filter(e=>!!(e&&typeof e==`object`&&`value`in e)).map(e=>({label:String(e.label??e.value),value:String(e.value)})):[]}catch{return[]}},toAttribute(e){return JSON.stringify(e??[])}},y={fromAttribute(e){if(e==null||e===``)return[];if(e===`*`)return`*`;try{let t=JSON.parse(e);return t===`*`?`*`:Array.isArray(t)?t.map(String):[]}catch{return[]}},toAttribute(e){return e===`*`?`*`:JSON.stringify(e??[])}},b=class extends o{constructor(...e){super(...e),this.options=[],this.value=[],this.showAllOption=!1,this.allLabel=`All`,this.disabled=!1,this.orientation=`vertical`,this.ariaLabel=null,this.optionElements=[],this.allOptionElement=null,this.handleAllChange=e=>{e.stopPropagation(),this.value=e.detail.checked?`*`:[],this.dispatchValueChange()},this.handleItemChange=(e,t)=>{if(t.stopPropagation(),this.isAllSelected)return;let l=t.detail.checked,r=this.selectedValues;this.value=l?[...r,e]:r.filter(t=>t!==e),this.dispatchValueChange()}}static{this.styles=_}connectedCallback(){this.hasAttribute(`role`)||this.setAttribute(`role`,`group`),super.connectedCallback()}updated(e){e.has(`options`)||e.has(`showAllOption`)?this.rebuildOptionElements():(e.has(`value`)||e.has(`disabled`))&&this.updateOptionStates()}firstUpdated(){this.rebuildOptionElements()}focus(e){this.optionElements.find(e=>!e.disabled)?.focus(e)}get isAllSelected(){return this.value===`*`}get selectedValues(){return this.isAllSelected?this.options.map(e=>e.value):Array.isArray(this.value)?this.value:[]}dispatchValueChange(){let e=this.isAllSelected?`*`:[...this.selectedValues];this.dispatchEvent(new CustomEvent(`pk-change`,{detail:{value:e},bubbles:!0,composed:!0})),this.dispatchEvent(new Event(`change`,{bubbles:!0,composed:!0}))}rebuildOptionElements(){let e=this.shadowRoot?.querySelector(`.options`);if(e){for(let e of this.optionElements)e.remove();if(this.optionElements=[],this.allOptionElement=null,this.showAllOption){let t=document.createElement(`pk-checkbox`);t.classList.add(`all-option`),t.append(this.allLabel),t.addEventListener(`pk-change`,this.handleAllChange),e.append(t),this.allOptionElement=t,this.optionElements.push(t)}for(let t of this.options){let l=document.createElement(`pk-checkbox`);l.checkboxValue=t.value,l.append(t.label),l.addEventListener(`pk-change`,e=>{this.handleItemChange(t.value,e)}),e.append(l),this.optionElements.push(l)}this.updateOptionStates()}}updateOptionStates(){this.allOptionElement&&(this.allOptionElement.checked=this.isAllSelected,this.allOptionElement.disabled=this.disabled);for(let e of this.options){let t=this.optionElements.find(t=>t!==this.allOptionElement&&t.checkboxValue===e.value);t&&(t.checked=this.isAllSelected||this.selectedValues.includes(e.value),t.disabled=this.disabled||this.isAllSelected)}}render(){return p`
            <div
                part="base"
                class=${i({options:!0,"options--horizontal":this.orientation===`horizontal`})}
            ></div>
        `}};c([n({attribute:`options`,converter:v})],b.prototype,`options`,void 0),c([n({attribute:`value`,converter:y})],b.prototype,`value`,void 0),c([n({type:Boolean,attribute:`show-all-option`})],b.prototype,`showAllOption`,void 0),c([n({attribute:`all-label`})],b.prototype,`allLabel`,void 0),c([n({type:Boolean,reflect:!0})],b.prototype,`disabled`,void 0),c([n({reflect:!0})],b.prototype,`orientation`,void 0),c([n({attribute:`aria-label`})],b.prototype,`ariaLabel`,void 0),c([a()],b.prototype,`optionElements`,void 0),b=c([f(`pk-checkbox-select`)],b);var x=l({tagName:`pk-checkbox-select`,elementClass:b,react:g.default,events:{onPkChange:`pk-change`,onNativeChange:`change`}}),S=g.forwardRef(function({disabled:t,onChange:l,onPkChange:r,...u},a){let o=g.useCallback(e=>{if(r?.(e),!l)return;let t=e.detail;t&&`value`in t&&l(t.value)},[l,r]);return h.jsx(x,{ref:a,...u,...e([`disabled`],{disabled:t}),...l||r?{onPkChange:o}:{}})});S.displayName=`CheckboxSelect`;var C=({form:e,field:t})=>{let{value:l,setValue:u,errors:a}=m(e,t.name);return h.jsx(r,{name:t.name,label:t.label,instructions:t.instructions,warning:t.warning,required:t.required,errors:a,children:h.jsx(S,{options:t.options||[],value:l??[],onChange:u,showAllOption:t.showAllOption??!1,allLabel:t.allLabel,disabled:t.disabled})})};export{C as CheckboxSelectField};
//# sourceMappingURL=CheckboxSelectField-Bg3jHPxk.js.map