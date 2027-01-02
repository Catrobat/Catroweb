/* global globalConfiguration */

import MessageDialogs from '../Components/MessageDialogs'
import AcceptLanguage from './AcceptLanguage.js'

export class ApiFetch {
  constructor(url, method = 'GET', data = undefined, expect = 'none') {
    this.url = url
    this.method = method
    this.data = data
    this.expect = expect
  }

  generateAuthenticatedFetch() {
    const config = {
      method: this.method,
      credentials: 'same-origin',
      // The API words its validation errors in this language, else in the browser's.
      headers: { 'Accept-Language': new AcceptLanguage().get() },
    }

    if (this.data !== undefined) {
      config.body = JSON.stringify(this.data)
      config.headers['Content-type'] = 'application/json'
    }

    return window.fetch(this.url, config)
  }

  async run() {
    const response = await this.generateAuthenticatedFetch()

    let data
    try {
      switch (this.expect) {
        case 'json':
          data = await response.json()
          break
        case 'text':
          data = await response.text()
          break
        case 'blob':
          data = await response.blob()
          break
        case 'arrayBuffer':
          data = await response.arrayBuffer()
          break
      }
    } catch (cause) {
      if (response.ok) throw cause
      const error = new Error(`ERROR ${response.status}: Failed to read response body`, { cause })
      error.status = response.status
      throw error
    }

    if (response.ok) {
      return Promise.resolve(data)
    } else {
      const errorMessage = `ERROR ${response.status}: ${JSON.stringify(data)}`
      const error = new Error(errorMessage)
      error.status = response.status
      return Promise.reject(error)
    }
  }
}

export class ApiPatchFetch {
  constructor(
    url,
    data,
    componentName,
    unspecifiedErrorText,
    successCallback,
    otherErrorMessages = undefined,
    finalCallback = undefined,
  ) {
    this.url = url
    this.data = data
    this.componentName = componentName
    if (typeof unspecifiedErrorText === 'string' && unspecifiedErrorText.length > 0) {
      this.unspecifiedErrorText = unspecifiedErrorText
    } else {
      this.unspecifiedErrorText = globalConfiguration.messages.unspecifiedErrorText
    }
    this.successCallback = successCallback
    this.otherErrorMessages = otherErrorMessages
    this.finalCallback = finalCallback
  }

  run() {
    new ApiFetch(this.url, 'PATCH', this.data)
      .generateAuthenticatedFetch()
      .then(async (response) => {
        switch (response.status) {
          case 204:
            if (typeof this.successCallback === 'function') {
              this.successCallback()
            }
            break
          case 401:
            // Invalid credentials
            console.error(`${this.componentName} ERROR 401: Invalid credentials`, response)
            MessageDialogs.showErrorMessage(globalConfiguration.messages.authenticationErrorText)
            break
          case 422:
            await response.json().then((body) => {
              console.error(`${this.componentName} ERROR 422`, body, response)
              const details = body?.error?.details
              if (Array.isArray(details)) {
                MessageDialogs.showErrorList(details.map((d) => d.message))
              } else if (body?.error?.message) {
                MessageDialogs.showErrorMessage(body.error.message)
              } else {
                MessageDialogs.showErrorList(body)
              }
            })
            break
          default:
            console.error(`${this.componentName} ERROR ${response.status}`, response)
            if (Object.hasOwn(this.otherErrorMessages ?? {}, response.status)) {
              const errorHandler = this.otherErrorMessages[response.status]
              if (typeof errorHandler === 'function') {
                await errorHandler(response)
              } else if (typeof errorHandler === 'string') {
                MessageDialogs.showErrorMessage(errorHandler)
              } else {
                MessageDialogs.showErrorMessage(this.unspecifiedErrorText)
              }
            } else {
              MessageDialogs.showErrorMessage(this.unspecifiedErrorText)
            }
            break
        }
        if (typeof this.finalCallback === 'function') this.finalCallback()
      })
      .catch((reason) => {
        console.error(`${this.componentName} FAILURE`, reason)
        MessageDialogs.showErrorMessage(this.unspecifiedErrorText)
        if (typeof this.finalCallback === 'function') this.finalCallback()
      })
  }
}

export class ApiDeleteFetch {
  constructor(
    url,
    componentName,
    unspecifiedErrorText,
    successCallback,
    otherErrorMessages = undefined,
    finalCallback = undefined,
  ) {
    this.url = url
    this.componentName = componentName
    if (typeof unspecifiedErrorText === 'string' && unspecifiedErrorText.length > 0) {
      this.unspecifiedErrorText = unspecifiedErrorText
    } else {
      this.unspecifiedErrorText = globalConfiguration.messages.unspecifiedErrorText
    }
    this.successCallback = successCallback
    this.otherErrorMessages = otherErrorMessages
    this.finalCallback = finalCallback
  }

  run() {
    new ApiFetch(this.url, 'DELETE')
      .generateAuthenticatedFetch()
      .then(async (response) => {
        switch (response.status) {
          case 204:
            if (typeof this.successCallback === 'function') {
              this.successCallback()
            }
            break
          case 401:
            // Invalid credentials
            console.error(`${this.componentName} ERROR 401: Invalid credentials`, response)
            MessageDialogs.showErrorMessage(globalConfiguration.messages.authenticationErrorText)
            break
          default:
            console.error(`${this.componentName} ERROR ${response.status}`, response)
            if (Object.hasOwn(this.otherErrorMessages ?? {}, response.status)) {
              const errorHandler = this.otherErrorMessages[response.status]
              if (typeof errorHandler === 'function') {
                await errorHandler(response)
              } else if (typeof errorHandler === 'string') {
                MessageDialogs.showErrorMessage(errorHandler)
              } else {
                MessageDialogs.showErrorMessage(this.unspecifiedErrorText)
              }
            } else {
              MessageDialogs.showErrorMessage(this.unspecifiedErrorText)
            }
            break
        }
        if (typeof this.finalCallback === 'function') this.finalCallback()
      })
      .catch((reason) => {
        console.error(`${this.componentName} FAILURE`, reason)
        MessageDialogs.showErrorMessage(this.unspecifiedErrorText)
        if (typeof this.finalCallback === 'function') this.finalCallback()
      })
  }
}
