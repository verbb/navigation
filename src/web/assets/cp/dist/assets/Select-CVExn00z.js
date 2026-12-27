import{r as e}from"./rolldown-runtime-XKyaHtl9.js";import{c as t,d as n,l as r,s as i,u as a}from"./Field-BaSTYsmt.js";import{l as o,t as s}from"./pk-select-ChyueLu2-Du7Hx9LQ.js";import{G as c,I as l,L as u,R as d,U as f,z as p}from"./unsafe-html-C6jvG6Dp.js";var m=n(),h=e(a(),1),g=c`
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
`,_=class extends u{constructor(...e){super(...e),this.label=``,this.hidden=!1,this.labelId=i(`pk-option-group-label`)}static{this.styles=g}connectedCallback(){super.connectedCallback(),this.setAttribute(`role`,`group`),this.setAttribute(`aria-labelledby`,this.labelId)}render(){return f`
            <div part="label" class="label" id=${this.labelId}>${this.label}</div>
            <div role="presentation">
                <slot></slot>
            </div>
        `}};d([l({reflect:!0})],_.prototype,`label`,void 0),d([l({type:Boolean,reflect:!0})],_.prototype,`hidden`,void 0),_=d([p(`pk-option-group`)],_);var v=r({tagName:`pk-select`,elementClass:s,react:h.default,events:{onPkChange:`pk-change`,onPkClear:`pk-clear`,onInput:`input`,onChange:`change`,onFocusOut:`focusout`,onPkShow:`pk-show`,onPkAfterShow:`pk-after-show`,onPkHide:`pk-hide`,onPkAfterHide:`pk-after-hide`,onPkOpenChange:`pk-open-change`}}),y=r({tagName:`pk-option`,elementClass:o,react:h.default,events:{onPkOptionSelect:`pk-option-select`,onPkOptionHighlight:`pk-option-highlight`}}),b=r({tagName:`pk-option-group`,elementClass:_,react:h.default}),x=(0,h.forwardRef)(function(e,n){let{disabled:r,invalid:i,clearable:a,multiple:o,open:s,...c}=e;return(0,m.jsx)(v,{ref:n,...c,...t([`disabled`,`invalid`,`clearable`,`multiple`,`open`],{disabled:r,invalid:i,clearable:a,multiple:o,open:s})})});x.displayName=`Select`;var S=(0,h.forwardRef)(function(e,n){let{disabled:r,selected:i,highlighted:a,hidden:o,...s}=e;return(0,m.jsx)(y,{ref:n,...s,...t([`disabled`,`selected`,`highlighted`,`hidden`],{disabled:r,selected:i,highlighted:a,hidden:o})})});S.displayName=`Option`;var C=b;export{C as n,x as r,S as t};
//# sourceMappingURL=Select-CVExn00z.js.map