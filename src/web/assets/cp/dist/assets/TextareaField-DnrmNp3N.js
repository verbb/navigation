import{a as e,c,d,l,s,t,u}from"./Field-B62D2BwS.js";import{B as i,G as a,Q as r,U as o,V as _,W as f,Y as p,m,q as h,z as g}from"./pk-state-panel-cNYYtD_p-BJI04pci.js";import{n,t as v}from"./pk-form-associated-element-CpWexmkG-BEkEDv_R.js";import{t as y}from"./mirror-validator-BkZlEv1Z-B4brmPPF.js";import{t as b}from"./required-validator-I58oJGZ3-BViBIKMx.js";import{n as x,t as S}from"./field-labels-pY-gQDwQ-DsH22fIS.js";import{n as C,t as w}from"./live-DPQZN4Eh.js";import{t as T}from"./useEngineField-xeS39eN0.js";var E=d(),D=r(u(),1),O=p`
    @layer pk-component {
        :host {
            display: block;
            width: 100%;
            font-family: var(--pk-font-family);
            font-size: var(--pk-font-size-base);
            line-height: var(--pk-line-height);
        }

        .textarea {
            display: block;
            width: 100%;
            min-height: 5rem;
            margin: 0;
            padding: 7px 10px;
            border: var(--pk-input-border);
            border-radius: var(--pk-textarea-border-radius, var(--pk-radius-md));
            background: var(--pk-input-bg);
            background-clip: padding-box;
            /* Craft CP body / field value text. */
            color: var(--pk-color-gray-700);
            font: inherit;
            line-height: 1.4;
            resize: vertical;
            appearance: none;
            box-sizing: border-box;
            outline: none;
            transition: border-color 0.12s ease, box-shadow 0.12s ease;
        }

        .textarea::placeholder {
            color: var(--pk-input-placeholder-color, var(--pk-color-gray-400));
        }

        /* Craft: focus is box-shadow only — do not also flip border-color (double ring). */
        :host(:not([invalid]):not(:state(user-invalid))) .textarea:focus,
        :host(:not([invalid]):not(:state(user-invalid))) .textarea:focus-visible,
        :host([data-state='focus-visible']:not([invalid]):not(:state(user-invalid))) .textarea {
            box-shadow: var(--pk-input-focus-shadow);
        }

        .textarea:disabled {
            cursor: not-allowed;
            opacity: 0.5;
            background: var(--pk-color-gray-50);
        }

        :host([invalid]) .textarea,
        :host(:state(user-invalid)) .textarea {
            border-color: var(--pk-color-rose-600);
        }

        :host([invalid]) .textarea:focus,
        :host([invalid]) .textarea:focus-visible,
        :host([invalid][data-state='focus-visible']) .textarea,
        :host(:state(user-invalid)) .textarea:focus,
        :host(:state(user-invalid)) .textarea:focus-visible {
            box-shadow: var(--pk-input-invalid-focus-shadow);
        }

        /* Editable-table cells (v1): flush into the row and fill cell height.
         * Chain height through form-control — percentage on .textarea alone
         * doesn't resolve when the wrapper sizes to content (rows / min-height). */
        :host([fit-cell]),
        :host([data-editable-table-input]) {
            display: block;
            height: 100%;
            min-height: 100%;
            box-sizing: border-box;
            overflow: hidden;
        }

        :host([fit-cell]) .form-control,
        :host([data-editable-table-input]) .form-control {
            display: flex;
            flex-direction: column;
            height: 100%;
            min-height: 100%;
        }

        :host([fit-cell]) .textarea,
        :host([data-editable-table-input]) .textarea {
            flex: 1 1 auto;
            border: none;
            border-radius: 0;
            background: transparent;
            box-shadow: none;
            height: 100%;
            min-height: 0;
            max-height: 100%;
            /* Match text-cell inset (v1 py-1.5 / px-2). 0.5rem block padding +
             * line-height 1.4 overflows the 34px et cell and shows a scrollbar
             * even for empty / single-line notes. */
            padding: 0.375rem 0.5rem;
            line-height: 1.25;
            overflow-x: hidden;
            overflow-y: auto;
            resize: none;
        }

        :host([fit-cell]:not([invalid]):not(:state(user-invalid))) .textarea:focus,
        :host([fit-cell]:not([invalid]):not(:state(user-invalid))) .textarea:focus-visible,
        :host([fit-cell][data-state='focus-visible']:not([invalid]):not(:state(user-invalid))) .textarea,
        :host([data-editable-table-input]:not([invalid]):not(:state(user-invalid))) .textarea:focus,
        :host([data-editable-table-input]:not([invalid]):not(:state(user-invalid))) .textarea:focus-visible,
        :host([data-editable-table-input][data-state='focus-visible']:not([invalid]):not(:state(user-invalid))) .textarea {
            border: none;
            box-shadow: inset 0 0 0 1px var(--pk-color-gray-200);
        }

        :host([fit-cell][invalid]) .textarea,
        :host([fit-cell]:state(user-invalid)) .textarea,
        :host([fit-cell][invalid]) .textarea:focus,
        :host([fit-cell][invalid]) .textarea:focus-visible,
        :host([fit-cell]:state(user-invalid)) .textarea:focus,
        :host([fit-cell]:state(user-invalid)) .textarea:focus-visible,
        :host([data-editable-table-input][invalid]) .textarea,
        :host([data-editable-table-input]:state(user-invalid)) .textarea,
        :host([data-editable-table-input][invalid]) .textarea:focus,
        :host([data-editable-table-input][invalid]) .textarea:focus-visible,
        :host([data-editable-table-input]:state(user-invalid)) .textarea:focus,
        :host([data-editable-table-input]:state(user-invalid)) .textarea:focus-visible {
            border: none;
            box-shadow: inset 0 0 0 1px var(--pk-color-rose-600);
        }
    }
`,k=class extends v{constructor(...e){super(...e),this.assumeInteractionOn=[`blur`,`input`],this.hasSlotController=new m(this,`instructions`,`hint`,`label`),this.controlId=s(`pk-textarea`),this.placeholder=``,this._value=null,this.defaultValue=null,this.size=`default`,this.label=``,this.ariaLabel=null,this.instructions=``,this.readonly=!1,this.invalid=!1,this.fitCell=!1,this.withLabel=!1,this.withInstructions=!1}static{this.styles=[e,O]}static get validators(){return[...super.validators,y(),b()]}get value(){return this.valueHasChanged?this._value??``:this._value??this.defaultValue??``}set value(e){let c=e??``;this._value!==c&&(this.valueHasChanged=!0,this._value=c)}connectedCallback(){this.instructions=x(this,this.instructions),this.hasAttribute(`with-hint`)&&(this.withInstructions=!0),super.connectedCallback()}syncFormValue(){this.setValue(this.value||``)}resetToDefaultValue(){this.valueHasChanged=!1,this._value=null}restoreFormState(e){typeof e==`string`&&(this.value=e)}formResetCallback(){this.valueHasChanged=!1,this._value=null,this.input&&(this.input.value=this.defaultValue??``),super.formResetCallback()}updated(e){(e.has(`value`)||e.has(`defaultValue`))&&this.setState(`blank`,!this.value),super.updated(e)}syncStandaloneAria(){if(!this.input)return;let e=this.hasLabelContent(),c=this.hasInstructionsContent();n({control:this.input,labelId:`${this.controlId}-label`,instructionsId:`${this.controlId}-instructions`,hasLabel:e,hasInstructions:c,required:this.required,invalid:this.invalid||!this.internals.validity.valid})}hasLabelContent(){return!!this.label||this.hasSlotController.test(`label`,this.withLabel)}hasInstructionsContent(){return S((e,c)=>this.hasSlotController.test(e,c),this.instructions,this.withInstructions)}focus(e){this.input?.focus(e)}blur(){this.input?.blur()}handleInput(){this.value=this.input.value,this.dispatchEvent(new Event(`input`,{bubbles:!0,composed:!0}))}handleChange(e){this.value=this.input.value,e.stopPropagation(),this.dispatchEvent(new Event(`change`,{bubbles:!0,composed:!0}))}render(){let e=this.hasLabelContent(),c=this.hasInstructionsContent();return h`
            <div part="form-control" class="form-control">
                ${e?h`
                        <label
                            part="label"
                            class="form-control__label"
                            id=${`${this.controlId}-label`}
                            for=${`${this.controlId}-control`}
                        >
                            <slot name="label">${this.label}</slot>
                        </label>
                    `:a}

                ${c?h`
                        <p
                            part="instructions"
                            class="form-control__instructions"
                            id=${`${this.controlId}-instructions`}
                        >
                            <slot name="instructions">${this.instructions}</slot>
                            <slot name="hint"></slot>
                        </p>
                    `:a}

                <textarea
                    part="textarea"
                    class="textarea"
                    id=${e?`${this.controlId}-control`:a}
                    aria-label=${this.ariaLabel??a}
                    rows=${C(this.fitCell?this.rows??1:this.rows)}
                    .value=${w(this.value)}
                    placeholder=${this.placeholder||a}
                    maxlength=${C(this.maxlength)}
                    ?disabled=${this.disabled}
                    ?readonly=${this.readonly}
                    ?required=${this.required}
                    @input=${this.handleInput}
                    @change=${this.handleChange}
                    @focus=${()=>this.dispatchEvent(new Event(`focus`,{bubbles:!0,composed:!0}))}
                    @blur=${()=>this.dispatchEvent(new Event(`blur`,{bubbles:!0,composed:!0}))}
                ></textarea>
            </div>
        `}};o([g(`textarea`)],k.prototype,`input`,void 0),o([_()],k.prototype,`placeholder`,void 0),o([i()],k.prototype,`value`,null),o([_({attribute:`value`,reflect:!0})],k.prototype,`defaultValue`,void 0),o([_({reflect:!0})],k.prototype,`size`,void 0),o([_()],k.prototype,`label`,void 0),o([_({attribute:`aria-label`})],k.prototype,`ariaLabel`,void 0),o([_()],k.prototype,`instructions`,void 0),o([_({type:Boolean,reflect:!0})],k.prototype,`readonly`,void 0),o([_({type:Boolean,reflect:!0})],k.prototype,`invalid`,void 0),o([_({type:Boolean,reflect:!0,attribute:`fit-cell`})],k.prototype,`fitCell`,void 0),o([_({type:Number})],k.prototype,`rows`,void 0),o([_({type:Number,attribute:`max-length`})],k.prototype,`maxlength`,void 0),o([_({attribute:`with-label`,type:Boolean})],k.prototype,`withLabel`,void 0),o([_({attribute:`with-instructions`,type:Boolean})],k.prototype,`withInstructions`,void 0),k=o([f(`pk-textarea`)],k);var A=l({tagName:`pk-textarea`,elementClass:k,react:D.default,events:{onInput:`input`,onChange:`input`,onFocus:`focus`,onBlur:`blur`}}),j=D.forwardRef(function(e,d){let{disabled:l,readonly:s,invalid:t,fitCell:u,...i}=e;return E.jsx(A,{ref:d,...i,...c([`disabled`,`readonly`,`invalid`,`fitCell`],{disabled:l,readonly:s,invalid:t,fitCell:u})})});j.displayName=`Textarea`;var M=({form:e,field:c})=>{let{value:d,setValue:l,setTouched:s,errors:u,isInvalid:i}=T(e,c.name);return E.jsx(t,{name:c.name,label:c.label,instructions:c.instructions,warning:c.warning,required:c.required,translatable:c.translatable,errors:u,children:E.jsx(j,{value:String(d??``),onInput:e=>l(e.target.value??``),onBlur:s,placeholder:c.placeholder,disabled:c.disabled,invalid:i})})};export{M as TextareaField};
//# sourceMappingURL=TextareaField-DnrmNp3N.js.map