@web @profile_page
Feature: As a user I want to see an error and be able to retry when requesting the verification mail fails

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded

  Scenario: An unexpected server error shows the failure message and re-enables the button
    Given fetch requests to "verify" answer with status 503
    When I activate the button "#btn-verify-account"
    Then I wait for the element "#share-snackbar-label" to contain "Oops, something did not work. Please try again!"
    And the element "#btn-verify-account" should not be disabled

  Scenario: A network error shows the failure message and re-enables the button
    Given fetch requests to "verify" answer with status 0
    When I activate the button "#btn-verify-account"
    Then I wait for the element "#share-snackbar-label" to contain "Oops, something did not work. Please try again!"
    And the element "#btn-verify-account" should not be disabled
