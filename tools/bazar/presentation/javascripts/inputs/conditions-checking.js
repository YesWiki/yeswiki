const ConditionsChecking = {
  checkDelay: 500,
  conditionsCache: [],
  fieldNamesCache: {},
  triggersCache: {},
  boolList: ['false', 'true'],
  operationsList: ['!(', 'not(', 'not (', '(', ')'],
  operationsListIncludInSpaceParenthesis: ['and', 'or'],
  conditionsList: [
    'match',
    '==',
    '!=',
    ' in',
    '|length ==',
    '|length !=',
    '|length <',
    '|length <=',
    '|length >=',
    '|length >',
    ' is empty',
    ' is not empty',
  ],
  pregQuote(input) {
    return `${input}`.replace(
      new RegExp('[.\\[\\]\\^(){}!=\\\\+*?$<>|:]', 'g'),
      '\\$&',
    )
  },
  updateOperationData(data, rest, condition, element) {
    const newIndex =
      rest === null || rest === undefined
        ? -1
        : condition.length - rest[0].length
    if (
      Object.keys(data).length === 0 ||
      data.indexOf === null ||
      data.indexOf === undefined
    ) {
      data.indexOf = -1
    }
    if (newIndex > -1 && (newIndex < data.indexOf || data.indexOf < 0)) {
      data.indexOf = newIndex
      data.element = element
      data.fullRest = rest[1]
    }
  },
  updateObject(data, condition, names) {
    const result = {}
    if (data.indexOf < 0) {
      result[names.current] = condition
      result[names.rest] = ''
      result[names.element] = ''
    } else {
      result[names.current] = condition.substr(0, data.indexOf).trim()
      result[names.element] = data.element
      result[names.rest] = condition
        .substr(data.indexOf + data.fullRest.length)
        .trim()
    }
    return result
  },
  getFirstOperation(parsingObject) {
    const condition = parsingObject.restOfCondition.trim()
    const data = {}
    for (let index = 0; index < this.operationsList.length; index++) {
      const element = this.operationsList[index]
      const rest = condition.match(
        new RegExp(`(${this.pregQuote(element)})(.*)$`, 'i'),
      )
      this.updateOperationData(data, rest, condition, element)
    }
    for (
      let index = 0;
      index < this.operationsListIncludInSpaceParenthesis.length;
      index++
    ) {
      const element = this.operationsListIncludInSpaceParenthesis[index]
      const rest = condition.match(
        new RegExp(`((?<= |\\)|^)${element}(?= |\\)))(.*)$`, 'i'),
      )
      this.updateOperationData(data, rest, condition, element)
    }
    return this.updateObject(data, condition, {
      current: 'currentCondition',
      rest: 'restOfCondition',
      element: 'operation',
    })
  },
  addCondition(condition) {
    const conditionLocal = condition.trim()
    const data = {}
    for (let index = 0; index < this.conditionsList.length; index++) {
      const element = this.conditionsList[index]
      const rest = conditionLocal.match(
        new RegExp(`(${this.pregQuote(element)})(.*)$`, 'i'),
      )
      this.updateOperationData(data, rest, conditionLocal, element)
    }
    for (let index = 0; index < this.boolList.length; index++) {
      const element = this.boolList[index]
      const rest = conditionLocal.match(
        new RegExp(`(${this.pregQuote(element)})(.*)$`, 'i'),
      )
      this.updateOperationData(data, rest, conditionLocal, element)
    }
    return this.updateObject(data, conditionLocal, {
      current: 'leftPart',
      rest: 'rightPart',
      element: 'typeOfCondition',
    })
  },
  getCheckboxValues(field) {
    const result = []
    $(field)
      .find('input[type=checkbox]')
      .each(function () {
        if ($(this).prop('checked') === true) {
          const name = $(this).attr('name')
          let value = name.match(/\[[A-Za-z0-9_-]+\]/)[0]
          value = value.substr(1, value.length - 2)
          result.push(value)
        }
      })
    return result
  },
  getCheckboxTagValues(field) {
    let result = []
    const value = $(field).val()
    if (value.trim() !== '') {
      result = value.split(',')
    }
    return result
  },
  getRadioValues(inputs) {
    const result = []
    $(inputs).each(function () {
      if ($(this).prop('checked') === true) {
        result.push($(this).attr('value'))
      }
    })
    return result
  },
  getSelectValues(field) {
    const result = []
    const value = $(field).val()
    if (value.trim() !== '') {
      result.push(value.trim())
    }
    return result
  },
  getTextValue(field) {
    const value = $(field).val()
    return value ? value.trim() : ''
  },
  getTextareaValue(field) {
    let value = $(field).val()
    if (field.hasClass('summernote')) {
      if (value === '<p><br></p>') {
        return ''
      }
      value = value.replace(/^<p>/, '').replace(/<\/p>$/, '')
    }
    return value ? value.trim() : ''
  },
  getImageSrc(field) {
    let src = ''
    if ($(field).is('output')) {
      src = this.getFilename($(field).find('img').attr('src'))
    } else {
      const upload = $(field).children('#imagebf_image-upload.tab-pane.active')
      if (upload.length) {
        src = this.getFilename($(upload).find('input').val())
      } else {
        const url = $(field).children('#imagebf_image-url.tab-pane.active')
        if (url.length) {
          src = this.getFilename($(url).find('input').val())
        }
      }
    }
    return src ? src.trim() : ''
  },
  getFileSrc(field) {
    let src = ''
    if ($(field).is('a')) {
      src = field.attr('download')
      if (!src) {
        src = this.getFilename(field.attr('href'))
      }
    } else {
      const upload = $(field).children('[id$="-upload"].tab-pane.active')
      if (upload.length) {
        src = this.getFilename($(upload).find('input').val())
      } else {
        const url = $(field).children('[id$="-url"].tab-pane.active')
        if (url.length) {
          src = this.getFilename($(url).find('input').val())
        }
      }
    }
    return src ? src.trim() : ''
  },
  getFilename(src) {
    return src ? src.split(/[\\/]/).pop().trim() : ''
  },
  getFieldNameValues(fieldName) {
    if (typeof this.fieldNamesCache[fieldName] === 'undefined') {
      return []
    }
    const fieldData = this.fieldNamesCache[fieldName]
    switch (fieldData.type) {
      case 'checkbox':
        return this.getCheckboxValues(fieldData.node)
      case 'checkboxtag':
        return this.getCheckboxTagValues(fieldData.node)
      case 'radio':
        return this.getRadioValues(fieldData.node)
      case 'select':
        return this.getSelectValues(fieldData.node)
      case 'text':
        return this.getTextValue(fieldData.node)
      case 'textarea':
        return this.getTextareaValue(fieldData.node)
      case 'image':
        return this.getImageSrc(fieldData.node)
      case 'file':
        return this.getFileSrc(fieldData.node)
      default:
        break
    }
    return []
  },
  extractValues(values) {
    if (values.trim() === '') {
      return []
    }
    let tempValues = values.trim()
    if (tempValues.substr(0, 1) === '[' && tempValues.substr(-1) === ']') {
      tempValues = tempValues.substr(1, tempValues.length - 2)
    }
    return tempValues.split(',')
  },
  commonForOperations(fieldName, values, extract) {
    const extractedValues = this.extractValues(values)
    for (let index = 0; index < extractedValues.length; index++) {
      if (extract.uniqueValues.indexOf(extractedValues[index].trim()) === -1) {
        extract.uniqueValues.push(extractedValues[index].trim())
      }
    }
    const fieldValues = this.getFieldNameValues(fieldName)
    for (let index = 0; index < fieldValues.length; index++) {
      if (extract.uniqueFieldValues.indexOf(fieldValues[index].trim()) === -1) {
        extract.uniqueFieldValues.push(fieldValues[index].trim())
      }
    }
  },
  isLength(fieldName, values, operation) {
    if (Number.isNaN(Number(values))) {
      return false
    }
    const fieldValues = this.getFieldNameValues(fieldName)
    const uniqueFieldValues = []
    for (let index = 0; index < fieldValues.length; index++) {
      if (uniqueFieldValues.indexOf(fieldValues[index].trim()) === -1) {
        uniqueFieldValues.push(fieldValues[index].trim())
      }
    }
    const { length } = fieldValues
    const number = Number(values)
    switch (operation) {
      case '==':
        return length === number
      case '!=':
        return length !== number
      case '<':
        return length < number
      case '<=':
        return length <= number
      case '>':
        return length > number
      case '>=':
        return length >= number
      default:
        return false
    }
  },
  match(fieldName, values) {
    const extract = {
      uniqueValues: [],
      uniqueFieldValues: [],
    }

    this.commonForOperations(fieldName, values, extract)
    if (extract.uniqueValues.length !== extract.uniqueFieldValues.length) {
      return false
    }

    const uniqueValuesRE = extract.uniqueValues.map((str) => {
      const match = str.match(/^\/(.*)\/([a-z]*)$/i)
      return match ? new RegExp(match[1], match[2]) : null
    })

    let result = true
    for (let index = 0; index < extract.uniqueFieldValues.length; index++) {
      if (
        !uniqueValuesRE.some((regex) =>
          regex.test(extract.uniqueFieldValues[index]),
        )
      ) {
        result = false
      }
    }
    return result
  },
  isEqual(fieldName, values) {
    if (
      typeof this.fieldNamesCache[fieldName] !== 'undefined' &&
      !this.fieldNamesCache[fieldName].isArray
    ) {
      return this.getFieldNameValues(fieldName) === values
    }
    const extract = {
      uniqueValues: [],
      uniqueFieldValues: [],
    }
    this.commonForOperations(fieldName, values, extract)
    if (extract.uniqueValues.length !== extract.uniqueFieldValues.length) {
      return false
    }
    let result = true
    for (let index = 0; index < extract.uniqueFieldValues.length; index++) {
      if (
        extract.uniqueValues.indexOf(extract.uniqueFieldValues[index]) === -1
      ) {
        result = false
      }
    }
    return result
  },
  isUnEqual(fieldName, values) {
    return !this.isEqual(fieldName, values)
  },
  isIn(fieldName, values) {
    if (
      typeof this.fieldNamesCache[fieldName] !== 'undefined' &&
      !this.fieldNamesCache[fieldName].isArray
    ) {
      return false
    }
    const extract = {
      uniqueValues: [],
      uniqueFieldValues: [],
    }
    this.commonForOperations(fieldName, values, extract)
    if (extract.uniqueFieldValues.length === 0) {
      return false
    }
    let result = false
    for (let index = 0; index < extract.uniqueFieldValues.length; index++) {
      if (extract.uniqueValues.indexOf(extract.uniqueFieldValues[index]) > -1) {
        result = true
      }
    }
    return result
  },
  isEmpty(fieldName) {
    return this.isEqual(fieldName, '')
  },
  isNotEmpty(fieldName) {
    return this.isUnEqual(fieldName, '')
  },
  renderCondition(structuredCondition) {
    if (
      typeof structuredCondition.leftPart !== 'undefined' &&
      typeof structuredCondition.rightPart !== 'undefined' &&
      typeof structuredCondition.typeOfCondition !== 'undefined'
    ) {
      return this.renderConditionSecured(
        structuredCondition.leftPart.trim(),
        structuredCondition.typeOfCondition.trim(),
        structuredCondition.rightPart.trim(),
      )
    }

    return null
  },
  renderConditionSecured(fieldName, condition, values) {
    switch (condition) {
      case 'match':
        return this.match(fieldName, values)
      case '==':
        return this.isEqual(fieldName, values)
      case '!=':
        return this.isUnEqual(fieldName, values)
      case 'in':
        return this.isIn(fieldName, values)
      case 'is empty':
        return this.isEmpty(fieldName)
      case 'is not empty':
        return this.isNotEmpty(fieldName)
      case '|length ==':
      case '|length !=':
      case '|length <':
      case '|length <=':
      case '|length >':
      case '|length >=':
        return this.isLength(
          fieldName,
          values,
          condition.substr('|length '.length),
        )
      case 'false':
        return false
      case 'true':
        return true
      case '':
        return null
      default:
        return false
    }
  },
  pushCondition(tokens, structuredCondition) {
    const result = this.renderCondition(structuredCondition)
    if (result !== null) {
      tokens.push(Boolean(result))
    }
  },
  /** Evaluates booleans joined by !, &&, || and parentheses; throws on anything else. */
  evaluateTokens(tokens) {
    if (tokens.length === 0) {
      return false
    }
    let position = 0
    const unexpected = () => {
      throw new Error(`Unexpected '${tokens[position]}' in condition`)
    }
    const primary = () => {
      const token = tokens[position]
      if (typeof token === 'boolean') {
        position++
        return token
      }
      if (token === '!') {
        position++
        return !primary()
      }
      if (token === '(') {
        position++
        const value = or()
        if (tokens[position] !== ')') unexpected()
        position++
        return value
      }
      return unexpected()
    }
    const and = () => {
      let value = primary()
      while (tokens[position] === '&&') {
        position++
        const right = primary()
        value = value && right
      }
      return value
    }
    const or = () => {
      let value = and()
      while (tokens[position] === '||') {
        position++
        const right = and()
        value = value || right
      }
      return value
    }
    const value = or()
    if (position !== tokens.length) unexpected()
    return value
  },
  renderBadFormatingError(structuredCondition, conditionData) {
    if (
      typeof structuredCondition.leftPart !== 'undefined' &&
      structuredCondition.leftPart.length !== 0
    ) {
      console.warn(
        `Left part ('${structuredCondition.leftPart}') should be empty before '${structuredCondition.operation}' in '${conditionData.condition}'`,
      )
      return true
    }
    return false
  },
  emptyCheckbox(element) {
    $(element)
      .find('input[type=checkbox]')
      .each(function () {
        $(this).prop('checked', false)
        $(this).trigger('change')
      })
  },
  setDefaultCheckbox(element) {
    $(element)
      .find('input[type=checkbox]:not([data-default])')
      .each(function () {
        $(this).prop('checked', false)
        $(this).trigger('change')
      })
    $(element)
      .find('input[type=checkbox][data-default]')
      .each(function () {
        const defaultVal = $(this).data('default')
        if (String(defaultVal) === 'checked') {
          $(this).prop('checked', true)
          $(this).trigger('change')
        }
      })
  },
  emptySelect(element) {
    $(element)
      .find('select')
      .each(function () {
        $(this).val('')
        $(this).trigger('change')
      })
  },
  setDefaultSelect(element) {
    $(element)
      .find('select[data-default]')
      .each(function () {
        const defaultVal = $(this).data('default')
        if (defaultVal !== null && defaultVal !== undefined) {
          $(this).val(defaultVal)
          $(this).trigger('change')
        }
      })
  },
  emptyRadio(element) {
    $(element)
      .find('input[type=radio]')
      .each(function () {
        $(this).prop('checked', false)
        $(this).trigger('change')
      })
  },
  setDefaultRadio(element) {
    $(element)
      .find('input[type=radio]:not([data-default])')
      .each(function () {
        $(this).prop('checked', false)
        $(this).trigger('change')
      })
    $(element)
      .find('input[type=radio][data-default]')
      .each(function () {
        const defaultVal = $(this).data('default')
        if (String(defaultVal) === 'checked') {
          $(this).prop('checked', true)
          $(this).trigger('change')
        }
      })
  },
  emptyTextarea(element) {
    $(element)
      .find('textarea')
      .each(function () {
        $(this).val('')
        $(this).trigger('change')
      })
  },
  emptyGeocode(element) {
    $(element)
      .find('div[class*="geocode-input"] input[type=hidden]')
      .each(function () {
        $(this).val('')
        $(this).trigger('change')
      })
  },
  hasTagsInput(element) {
    let result = false
    Object.values($(element)[0]).forEach((param) => {
      if (Object.keys(param).includes('tagsinput')) {
        result = true
      }
    })
    return result
  },
  emptyByTags(element) {
    $(element)
      .find('input.yeswiki-input-entries')
      .each(function () {
        if (ConditionsChecking.hasTagsInput(this)) {
          $(this).tagsinput('removeAll')
        }
      })
  },
  setDefaultByTags(element) {
    $(element)
      .find('input.yeswiki-input-entries')
      .each(function () {
        const propertyName = $(this).prop('name')
        const val = $(this).val()
        if (
          val.length === 0 &&
          propertyName.length > 0 &&
          typeof bazarlistTagsInputsData !== 'undefined' &&
          bazarlistTagsInputsData[propertyName] !== null &&
          bazarlistTagsInputsData[propertyName] !== undefined &&
          ConditionsChecking.hasTagsInput(this)
        ) {
          const selectedOptions =
            bazarlistTagsInputsData[propertyName].selectedOptions || []
          const existingTags =
            bazarlistTagsInputsData[propertyName].existingTags || []
          $(this).tagsinput('removeAll')
          selectedOptions.forEach((tag) => {
            if (existingTags[tag] !== null && existingTags[tag] !== undefined) {
              $(this).tagsinput('add', existingTags[tag])
            }
          })
        }
      })
  },
  emptyOthersInputs(element) {
    $(element)
      .find(
        'input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not(.yeswiki-input-entries)',
      )
      .each(function () {
        $(this).val('')
        $(this).trigger('change')
      })
  },
  emptyChildren(element) {
    this.emptyCheckbox(element)
    this.emptySelect(element)
    this.emptyTextarea(element)
    this.emptyRadio(element)
    this.emptyGeocode(element)
    this.emptyByTags(element)
    this.emptyOthersInputs(element)
  },
  setDefaultChildren(element) {
    this.setDefaultSelect(element)
    this.setDefaultRadio(element)
    this.setDefaultCheckbox(element)
    this.setDefaultByTags(element)
  },
  resolveCondition(id, cleanSubelements = true, elemsToClean = {}) {
    if (typeof this.conditionsCache[id] !== 'undefined') {
      const conditionData = this.conditionsCache[id]
      const stack = []
      for (const key in conditionData.structuredConditions) {
        stack.push(conditionData.structuredConditions[key])
      }
      const tokens = []
      let errorFound = false
      while (stack.length > 0 && !errorFound) {
        const structuredCondition = stack[0]
        stack.splice(0, 1)
        switch (structuredCondition.operation) {
          case '(':
          case '!(':
          case 'not(':
          case 'not (':
            if (
              this.renderBadFormatingError(structuredCondition, conditionData)
            ) {
              errorFound = true
            } else {
              if (structuredCondition.operation !== '(') {
                tokens.push('!')
              }
              tokens.push('(')
            }
            break
          case ')':
            this.pushCondition(tokens, structuredCondition)
            tokens.push(')')
            break
          case 'and':
            this.pushCondition(tokens, structuredCondition)
            tokens.push('&&')
            break
          case 'or':
            this.pushCondition(tokens, structuredCondition)
            tokens.push('||')
            break
          default:
            if (stack.length > 0) {
              errorFound = true
              console.warn(
                `Unknown operation '${structuredCondition.operation}' in '${conditionData.condition}'`,
              )
            }
            this.pushCondition(tokens, structuredCondition)
            break
        }
      }
      let display = false
      try {
        display = errorFound ? false : this.evaluateTokens(tokens)
      } catch (error) {
        console.warn(error)
        display = false
      }
      const clean = Number($(conditionData.node).data('noclean')) !== 1
      if (display) {
        const previousStateVisible =
          $(conditionData.node).filter(':visible').length > 0
        $(conditionData.node).show()
        window.dispatchEvent(new Event('resize'))
        if (clean && !previousStateVisible) {
          if (cleanSubelements) {
            this.setDefaultChildren(conditionData.node)
          } else {
            elemsToClean[id] = false
          }
        }
      } else {
        $(conditionData.node).hide()
        if (clean) {
          if (cleanSubelements) {
            this.emptyChildren(conditionData.node)
          } else {
            elemsToClean[id] = true
          }
        }
      }
    }
  },
  resolveTrigger(inputId) {
    if (typeof this.triggersCache[inputId] !== 'undefined') {
      const fieldsNames = this.triggersCache[inputId]
      const conditionsIds = []
      for (let index = 0; index < fieldsNames.length; index++) {
        const fieldName = fieldsNames[index]
        if (typeof this.fieldNamesCache[fieldName] !== 'undefined') {
          const fieldData = this.fieldNamesCache[fieldName]
          for (
            let indexCondition = 0;
            indexCondition < fieldData.conditionIds.length;
            indexCondition++
          ) {
            const id = fieldData.conditionIds[indexCondition]
            if (conditionsIds.indexOf(id) < 0) {
              conditionsIds.push(id)
            }
          }
        }
      }
      for (let index = 0; index < conditionsIds.length; index++) {
        const id = conditionsIds[index]
        this.resolveCondition(id)
      }
    }
  },
  registerTrigger(input, fieldName) {
    const inputId = $(input).attr('id')
    if (typeof this.triggersCache[inputId] === 'undefined') {
      this.triggersCache[inputId] = [fieldName]

      $(input).on('change input', () => {
        ConditionsChecking.resolveTrigger(inputId)
      })
    } else if (this.triggersCache[inputId].indexOf(fieldName) < 0) {
      this.triggersCache[inputId].push(fieldName)
    }
  },
  findCheckbox(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const node = $(
      `div[class*="group-checkbox-"][class*="${fieldName}"],ul[class*="group-checkbox-"][class*="${fieldName}"]`,
    ).filter(function (_index) {
      const classes = $(this).attr('class').split(' ')
      return (
        classes.filter(
          (className) => className.slice(-fieldName.length) === fieldName,
        ).length > 0
      )
    })
    if (node.length > 0) {
      const inputs = $(node).find('input[type=checkbox]')
      if (inputs.length > 0) {
        result.type = 'checkbox'
        result.node = node
        $(inputs).each(function () {
          ConditionsChecking.registerTrigger(this, fieldName)
        })
      }
    }
    return result
  },
  findCheckboxTag(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const node = $(`input[class$=${fieldName}].yeswiki-input-entries`)
    if (node.length > 0) {
      result.type = 'checkboxtag'
      result.node = node
      ConditionsChecking.registerTrigger(node, fieldName)
    }
    return result
  },
  findList(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const node = $(`select[name$=${fieldName}]`)
    if (node.length > 0) {
      result.type = 'select'
      result.node = node
      ConditionsChecking.registerTrigger(node, fieldName)
    }
    return result
  },
  findRadio(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const inputs = $(`input[name$=${fieldName}][type=radio]`)
    if (inputs.length > 0) {
      result.type = 'radio'
      result.node = inputs
      $(inputs).each(function () {
        ConditionsChecking.registerTrigger(this, fieldName)
      })
    }
    return result
  },
  findText(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const inputs = $(`input[name$=${fieldName}][type=text]`)
    if (inputs.length > 0) {
      result.type = 'text'
      result.isArray = false
      result.node = inputs
      $(inputs).each(function () {
        ConditionsChecking.registerTrigger(this, fieldName)
      })
    }
    return result
  },
  findTextarea(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const inputs = $(`textarea[name$=${fieldName}]`)
    if (inputs.length > 0) {
      result.type = 'textarea'
      result.isArray = false
      result.node = inputs
      $(inputs).each(function () {
        const vTextArea = $(this)

        if (
          vTextArea.hasClass('aceditor-textarea') ||
          vTextArea.hasClass('summernote')
        ) {
          const launchUpdateHandler = function () {
            let vLastValue = vTextArea.val()

            setInterval(() => {
              const vValue = vTextArea.val()

              if (vValue !== vLastValue) {
                vLastValue = vValue
                vTextArea.trigger('change')
              }
            }, ConditionsChecking.checkDelay)
          }

          launchUpdateHandler()
        }
        ConditionsChecking.registerTrigger(this, fieldName)
      })
    }
    return result
  },
  findImage(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const uploadDiv = $(`div[id$=image${fieldName}-upload]`)
    const imageOutput = $(`output[id$=img-image${fieldName}]`)
    if (uploadDiv.length || imageOutput.length) {
      result.type = 'image'
      result.isArray = false
      if (uploadDiv.length) {
        result.node = uploadDiv.parent()
        $(uploadDiv)
          .find('input')
          .each(function () {
            ConditionsChecking.registerTrigger(this, fieldName)
          })
      } else {
        result.node = imageOutput
        $(imageOutput).each(function () {
          ConditionsChecking.registerTrigger(this, fieldName)
        })
      }
    }
    return result
  },
  findFile(fieldName, result) {
    if (result.type !== '') {
      return result
    }
    const uploadDiv = $(`div[id=fichier${fieldName}-upload]`)
    const imageLink = $(`a[data-id=${fieldName}]`)
    if (uploadDiv.length || imageLink.length) {
      result.type = 'file'
      result.isArray = false
      if (uploadDiv.length) {
        result.node = uploadDiv.parent()
        $(result.node)
          .find('input')
          .each(function () {
            ConditionsChecking.registerTrigger(this, fieldName)
          })
      } else {
        result.node = imageLink
        $(imageLink).each(function () {
          ConditionsChecking.registerTrigger(this, fieldName)
        })
      }
    }
    return result
  },
  extractFieldNode(fieldName) {
    let result = {
      type: '',
      isArray: true,
      node: {},
      conditionIds: [],
    }
    result = this.findCheckbox(fieldName, result)
    result = this.findCheckboxTag(fieldName, result)
    result = this.findRadio(fieldName, result)
    result = this.findList(fieldName, result)
    result = this.findText(fieldName, result)
    result = this.findTextarea(fieldName, result)
    result = this.findImage(fieldName, result)
    result = this.findFile(fieldName, result)

    return result
  },
  registerFieldName(fieldName, id) {
    if (typeof this.fieldNamesCache[fieldName] === 'undefined') {
      this.fieldNamesCache[fieldName] = this.extractFieldNode(fieldName)
      this.fieldNamesCache[fieldName].conditionIds.push(id)
    } else if (this.fieldNamesCache[fieldName].conditionIds.indexOf(id) < 0) {
      this.fieldNamesCache[fieldName].conditionIds.push(id)
    }
  },
  parseCondition(element) {
    const condition = $(element).data('conditionschecking')
    const id = this.conditionsCache.length
    this.conditionsCache.push({
      condition,
      node: element,
      structuredConditions: {},
    })

    let parsingObject = {
      restOfCondition: condition,
      currentCondition: '',
      operation: '',
    }
    while (parsingObject.restOfCondition.length > 0) {
      parsingObject = this.getFirstOperation(parsingObject)
      const indexForStructuredCondition = Object.keys(
        this.conditionsCache[id].structuredConditions,
      ).length
      this.conditionsCache[id].structuredConditions[
        indexForStructuredCondition
      ] = { operation: parsingObject.operation }
      let structuredCondition =
        this.conditionsCache[id].structuredConditions[
          indexForStructuredCondition
        ]
      if (parsingObject.currentCondition.length > 0) {
        structuredCondition = this.addCondition(parsingObject.currentCondition)
      } else {
        structuredCondition.leftPart = ''
        structuredCondition.rightPart = ''
        structuredCondition.typeOfCondition = ''
      }
      if (
        typeof structuredCondition.leftPart !== 'undefined' &&
        structuredCondition.leftPart.length > 0
      ) {
        const fieldName = structuredCondition.leftPart.trim()
        this.registerFieldName(fieldName, id)
      }
      for (const key in structuredCondition) {
        this.conditionsCache[id].structuredConditions[
          indexForStructuredCondition
        ][key] = structuredCondition[key]
      }
    }
  },
  init() {
    const conditionschecking = this
    $('div[data-conditionschecking]').each(function () {
      const element = $(this)
      conditionschecking.parseCondition(element)
    })
    const elemsToClean = {}
    for (let index = 0; index < this.conditionsCache.length; index++) {
      this.resolveCondition(index, false, elemsToClean)
    }
    for (const id in elemsToClean) {
      if (elemsToClean[id]) {
        const conditionData = this.conditionsCache[id]
        this.emptyChildren(conditionData.node)
      }
    }
  },
}

ConditionsChecking.init()
