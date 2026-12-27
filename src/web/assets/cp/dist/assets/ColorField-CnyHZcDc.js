import{c as e,d as t,l,t as r,u}from"./Field-B62D2BwS.js";import{B as a,G as o,Q as s,U as c,V as n,W as f,Y as d,i,q as p,z as m}from"./pk-state-panel-cNYYtD_p-BJI04pci.js";import{t as h}from"./pk-form-associated-element-CpWexmkG-BEkEDv_R.js";import{t as g}from"./mirror-validator-BkZlEv1Z-B4brmPPF.js";import{t as _}from"./required-validator-I58oJGZ3-BViBIKMx.js";import{t as v}from"./useEngineField-xeS39eN0.js";var y=t(),b=s(u(),1),x=d`
    @layer pk-component {
        :host {
            --pk-color-input-font-size: var(--pk-control-font-default);
            display: inline-block;
            position: relative;
            /* Former lg min-width — default now matches input default chrome. */
            min-width: 6.75rem;
            font-family: var(--pk-font-family);
            vertical-align: middle;
        }

        :host([size='xxs']) {
            --pk-color-input-font-size: var(--pk-control-font-xxs);
            min-width: 5.5rem;
        }

        :host([size='xs']) {
            --pk-color-input-font-size: var(--pk-control-font-xs);
            min-width: 5.5rem;
        }

        :host([size='sm']) {
            --pk-color-input-font-size: var(--pk-control-font-sm);
            min-width: 6.125rem;
        }

        :host([size='lg']),
        :host([size='xl']) {
            --pk-color-input-font-size: var(--pk-control-font-xl);
            min-width: 7.375rem;
        }

        :host([size='lg']) {
            --pk-color-input-font-size: var(--pk-control-font-lg);
        }

        :host([fit-cell]) {
            display: block;
            width: 100%;
            min-width: 0;
            max-width: 100%;
            height: 100%;
        }

        :host([fit-cell]) .root {
            display: block;
            width: 100%;
            height: 100%;
        }

        .root {
            position: relative;
            display: inline-block;
            width: 100%;
        }

        .swatch {
            position: absolute;
            top: 50%;
            left: 0.5rem;
            z-index: 2;
            width: 1.25rem;
            height: 1.25rem;
            transform: translateY(-50%);
            border-radius: var(--pk-radius-sm);
        }

        :host([size='xxs']) .swatch {
            left: 0.375rem;
            width: 1rem;
            height: 1rem;
        }

        :host([size='xs']) .swatch {
            left: 0.375rem;
            width: 1rem;
            height: 1rem;
        }

        :host([size='sm']) .swatch {
            left: 0.375rem;
            width: 1.25rem;
            height: 1.25rem;
        }

        :host([size='lg']) .swatch,
        :host([size='xl']) .swatch {
            left: 0.5rem;
            width: 1.5rem;
            height: 1.5rem;
        }

        :host([fit-cell]) .swatch {
            left: 0.5rem;
            width: 1rem;
            height: 1rem;
        }

        .swatch-preview {
            position: absolute;
            inset: 0;
            border-radius: inherit;
            box-shadow: inset 0 0 0 1px rgb(0 0 0 / 0.15);
        }

        .swatch-preview.is-transparent {
            background-color: #fff;
            background-image:
                linear-gradient(45deg, #d1d5db 25%, transparent 25%),
                linear-gradient(-45deg, #d1d5db 25%, transparent 25%),
                linear-gradient(45deg, transparent 75%, #d1d5db 75%),
                linear-gradient(-45deg, transparent 75%, #d1d5db 75%);
            background-size: 8px 8px;
            background-position: 0 0, 0 4px, 4px -4px, -4px 0;
        }

        .swatch-picker {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            margin: 0;
            padding: 0;
            border: 0;
            opacity: 0;
            cursor: pointer;
            appearance: none;
        }

        /* The color picker itself is invisible, so the swatch shows its focus. */
        .swatch:has(.swatch-picker:focus-visible) {
            /* The transparent outline remains visible in forced-colors mode. */
            outline: 2px solid transparent;
            outline-offset: 1px;
            box-shadow: var(--pk-shadow-focus-inset);
        }

        .swatch-picker:disabled {
            cursor: not-allowed;
        }

        .hash {
            position: absolute;
            top: 50%;
            left: 2.125rem;
            z-index: 1;
            transform: translateY(-50%);
            color: var(--pk-color-gray-300);
            font-family: var(--pk-font-family-mono, ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace);
            font-size: var(--pk-color-input-font-size);
            line-height: var(--pk-line-height-mono, 1.5);
            pointer-events: none;
            user-select: none;
        }

        :host([size='xxs']) .hash {
            left: 1.625rem;
        }

        :host([size='xs']) .hash {
            left: 1.625rem;
        }

        :host([size='sm']) .hash {
            left: 2rem;
        }

        :host([size='lg']) .hash,
        :host([size='xl']) .hash {
            left: 2.5rem;
        }

        :host([fit-cell]) .hash {
            left: 1.75rem;
        }

        .hex-input {
            display: block;
            width: 100%;
            /* Former lg — matches pk-input default chrome (~34px). */
            height: var(--pk-control-height-default);
            margin: 0;
            padding-inline: 3rem 0.75rem;
            border: var(--pk-input-border);
            border-radius: var(--pk-input-border-radius);
            background: var(--pk-input-bg);
            color: var(--pk-color-gray-700);
            font-family: var(--pk-font-family-mono, ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace);
            font-size: var(--pk-color-input-font-size);
            line-height: var(--pk-line-height-mono, 1.5);
            outline: none;
            box-sizing: border-box;
            transition: border-color 0.12s ease, box-shadow 0.12s ease;
        }

        :host([size='xxs']) .hex-input {
            height: var(--pk-control-height-xxs);
            padding-inline: 2.25rem 0.625rem;
        }

        :host([size='xs']) .hex-input {
            height: var(--pk-control-height-xs);
            padding-inline: 2.25rem 0.625rem;
        }

        :host([size='sm']) .hex-input {
            height: var(--pk-control-height-sm);
            padding-inline: 2.75rem 0.75rem;
        }

        :host([size='lg']) .hex-input {
            height: var(--pk-control-height-lg);
            padding-inline: 3.25rem 0.875rem;
        }

        :host([size='xl']) .hex-input {
            height: var(--pk-control-height-xl);
            padding-inline: 3.25rem 0.875rem;
        }

        :host([fit-cell]) .hex-input {
            width: 100%;
            max-width: 100%;
            height: 100%;
            padding-inline: 2.25rem 0.5rem;
            border: 0;
            border-radius: 0;
            background: transparent;
        }

        .hex-input:focus,
        .hex-input:focus-visible {
            border-color: var(--pk-color-sky-600);
            box-shadow: var(--pk-input-focus-shadow);
        }

        :host([invalid]) .hex-input:focus,
        :host([invalid]) .hex-input:focus-visible {
            border-color: var(--pk-color-rose-600);
            box-shadow: var(--pk-input-invalid-focus-shadow);
        }

        :host([fit-cell]:not([invalid])) .hex-input:focus,
        :host([fit-cell]:not([invalid])) .hex-input:focus-visible {
            box-shadow: inset 0 0 0 1px var(--pk-color-gray-200);
        }

        :host([fit-cell][invalid]) .hex-input,
        :host([fit-cell][invalid]) .hex-input:focus,
        :host([fit-cell][invalid]) .hex-input:focus-visible {
            box-shadow: inset 0 0 0 1px var(--pk-color-rose-600);
        }

        .hex-input:disabled {
            cursor: not-allowed;
            opacity: 0.5;
        }

        :host([invalid]) .hex-input {
            border-color: var(--pk-color-rose-600);
        }

        :host([disabled]) .swatch {
            opacity: 0.5;
        }
    }
`,S=`#000000`;function C(e){return String(e||``).replace(/^#/,``).replace(/[^0-9a-fA-F]/g,``).slice(0,6).toLowerCase()}var w=class extends h{constructor(...e){super(...e),this.assumeInteractionOn=[`blur`,`input`],this.size=`default`,this.fitCell=!1,this.readonly=!1,this.invalid=!1,this.value=``,this.defaultValue=``,this.ariaLabel=null,this.hexValue=``}static{this.styles=x}static get validators(){return[...super.validators,g(),_()]}focus(e){this.input?.focus(e)}connectedCallback(){super.connectedCallback(),this.syncHexFromValue()}willUpdate(e){e.has(`value`)&&this.syncHexFromValue(),super.willUpdate(e)}syncHexFromValue(){this.hexValue=C(this.value)}get validationTarget(){return this.input}syncFormValue(){let e=this.hexValue?`#${this.hexValue}`:``;this.setFormValue(e,e)}resetToDefaultValue(){this.value=this.defaultValue,this.hexValue=C(this.defaultValue)}restoreFormState(e){typeof e==`string`&&(this.value=e,this.hexValue=C(e))}emitChange(){let e=this.hexValue?`#${this.hexValue}`:``;this.value=e,this.dispatchEvent(new CustomEvent(`pk-change`,{detail:{value:e},bubbles:!0,composed:!0})),this.dispatchEvent(new Event(`input`,{bubbles:!0,composed:!0})),this.dispatchEvent(new Event(`change`,{bubbles:!0,composed:!0}))}handleHexBeforeInput(e){let t=e.target;e.inputType===`insertText`&&t.value.length>=6&&t.selectionStart===t.selectionEnd&&e.preventDefault()}handleHexInput(e){if(this.disabled||this.readonly)return;let t=e.target,l=C(t.value);if(t.value!==l){let e=C(t.value.slice(0,t.selectionStart??void 0)).length;t.value=l,t.setSelectionRange(e,e)}this.hexValue=l,this.emitChange()}handlePickerChange(e){if(this.disabled||this.readonly)return;let t=C(e.target.value);this.hexValue=t,this.emitChange()}render(){var e=this.hexValue,t,l;let r=e.length===6?`#${e}`:e.length===3?`#${(t=e).length===3?t.split(``).map(e=>`${e}${e}`).join(``):t}`:S,u=(l=this.hexValue).length!==3&&l.length!==6;return p`
            <div class="root">
                <div part="swatch" class="swatch">
                    <div
                        class=${i({"swatch-preview":!0,"is-transparent":u})}
                        style=${u?o:`background-color: ${r}`}
                    ></div>
                    <input
                        part="picker"
                        class="swatch-picker"
                        type="color"
                        .value=${r}
                        ?disabled=${this.disabled||this.readonly}
                        aria-label="Color picker"
                        @input=${this.handlePickerChange}
                    />
                </div>
                <span class="hash" aria-hidden="true">#</span>
                <input
                    part="input"
                    class="hex-input"
                    type="text"
                    inputmode="text"
                    autocomplete="off"
                    .value=${this.hexValue}
                    ?disabled=${this.disabled}
                    ?readonly=${this.readonly}
                    ?required=${this.required}
                    aria-label=${this.ariaLabel??o}
                    aria-invalid=${this.invalid?`true`:o}
                    @beforeinput=${this.handleHexBeforeInput}
                    @input=${this.handleHexInput}
                />
            </div>
        `}};c([n({reflect:!0})],w.prototype,`size`,void 0),c([n({type:Boolean,reflect:!0,attribute:`fit-cell`})],w.prototype,`fitCell`,void 0),c([n({type:Boolean,reflect:!0})],w.prototype,`readonly`,void 0),c([n({type:Boolean,reflect:!0})],w.prototype,`invalid`,void 0),c([n()],w.prototype,`value`,void 0),c([n({attribute:`default-value`})],w.prototype,`defaultValue`,void 0),c([n({attribute:`aria-label`})],w.prototype,`ariaLabel`,void 0),c([m(`.hex-input`)],w.prototype,`input`,void 0),c([a()],w.prototype,`hexValue`,void 0),w=c([f(`pk-color-input`)],w);var T=l({tagName:`pk-color-input`,elementClass:w,react:b.default,events:{onPkChange:`pk-change`,onInput:`input`,onNativeChange:`change`,onBlur:`blur`}}),E=b.forwardRef(function({disabled:t,readonly:l,readOnly:r,invalid:u,isInvalid:a,onChange:o,onValueChange:s,onPkChange:c,...n},f){let d=!!(u??a),i=!!(l??r),p=o??s,m=b.useCallback(e=>{if(c?.(e),!p)return;let t=e.detail;t&&`value`in t&&p(t.value??``)},[c,p]);return y.jsx(T,{ref:f,...n,...e([`disabled`,`readonly`,`invalid`],{disabled:t,readonly:i,invalid:d}),...p||c?{onPkChange:m}:{}})});E.displayName=`ColorInput`;var D=({form:e,field:t})=>{let{value:l,setValue:u,setTouched:a,errors:o,isInvalid:s}=v(e,t.name);return y.jsx(r,{name:t.name,label:t.label,instructions:t.instructions,warning:t.warning,required:t.required,errors:o,children:y.jsx(E,{value:String(l||``),onPkChange:e=>{u(e.detail?.value??``),a()},disabled:t.disabled,invalid:s})})};export{D as ColorField};
//# sourceMappingURL=ColorField-CnyHZcDc.js.map