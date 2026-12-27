import{c,d,l,s,u}from"./Field-B62D2BwS.js";import{l as a,t}from"./pk-select-BgUoyoV9-CeMpdvGh.js";import{H as r,Q as e,U as n,V as i,W as o,Y as f,q as p}from"./pk-state-panel-cNYYtD_p-BJI04pci.js";var m=d(),h=e(u(),1),g=f`
    @layer pk-component {
        :host {
            display: block;
        }

        /* Hard hex fallbacks: when groups portal outside pk-select, size-token
         * vars / theme tokens may be absent and invalid color inherits option black.
         * Weight/color match v1 ComboboxLabel / SelectLabel (text-slate-700, no font-medium). */
        .label {
            padding-block-start: var(--pk-select-group-label-padding-block-start, 8px);
            padding-block-end: var(--pk-select-group-label-padding-block-end, 2px);
            padding-inline: var(--pk-select-item-padding-inline, 10px);
            color: var(--pk-select-group-label-color, var(--pk-color-slate-700, rgba(96, 125, 159, 0.7)));
            font-family: var(--pk-font-family);
            /* Default matches v1 ComboboxLabel/SelectLabel text-xs (12px). */
            font-size: var(--pk-select-group-label-font-size, 12px);
            font-weight: 400;
            line-height: 1.3;
            /* Light-DOM ancestors (e.g. Formie empty dropzone text-center) must not center labels. */
            text-align: left;
            user-select: none;
            pointer-events: none;
        }

        :host([hidden]),
        :host([data-pk-filter-empty]) {
            display: none !important;
        }
    }
`,_=class extends r{constructor(...c){super(...c),this.label=``,this.hidden=!1,this.labelId=s(`pk-option-group-label`)}static{this.styles=g}connectedCallback(){super.connectedCallback(),this.setAttribute(`role`,`group`),this.setAttribute(`aria-labelledby`,this.labelId)}render(){return p`
            <div part="label" class="label" id=${this.labelId}>${this.label}</div>
            <div role="presentation">
                <slot></slot>
            </div>
        `}};n([i({reflect:!0})],_.prototype,`label`,void 0),n([i({type:Boolean,reflect:!0})],_.prototype,`hidden`,void 0),_=n([o(`pk-option-group`)],_);var v=l({tagName:`pk-select`,elementClass:t,react:h.default,events:{onPkChange:`pk-change`,onPkClear:`pk-clear`,onInput:`input`,onChange:`change`,onFocusOut:`focusout`,onPkShow:`pk-show`,onPkAfterShow:`pk-after-show`,onPkHide:`pk-hide`,onPkAfterHide:`pk-after-hide`,onPkOpenChange:`pk-open-change`}}),y=l({tagName:`pk-option`,elementClass:a,react:h.default,events:{onPkOptionSelect:`pk-option-select`,onPkOptionHighlight:`pk-option-highlight`}}),b=l({tagName:`pk-option-group`,elementClass:_,react:h.default}),x=h.forwardRef(function(d,l){let{disabled:s,invalid:u,clearable:a,multiple:t,open:r,...e}=d;return m.jsx(v,{ref:l,...e,...c([`disabled`,`invalid`,`clearable`,`multiple`,`open`],{disabled:s,invalid:u,clearable:a,multiple:t,open:r})})});x.displayName=`Select`;var S=h.forwardRef(function(d,l){let{disabled:s,selected:u,highlighted:a,hidden:t,...r}=d;return m.jsx(y,{ref:l,...r,...c([`disabled`,`selected`,`highlighted`,`hidden`],{disabled:s,selected:u,highlighted:a,hidden:t})})});S.displayName=`Option`;var C=b;export{C as n,x as r,S as t};
//# sourceMappingURL=Select-BU5ITwoY.js.map