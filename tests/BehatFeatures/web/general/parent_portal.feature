@web
Feature: Parent Portal

  Background:
    Given there are users:
      | id | name       | password | email              | date_of_birth | is_minor | consent_status | parent_email       | verified |
      | 1  | ChildOne   | 123456   | child1@catrobat.at | 2018-06-15    | true     | granted        | parent@catrobat.at | true     |
      | 2  | ChildTwo   | 123456   | child2@catrobat.at | 2019-01-10    | true     | pending        | parent@catrobat.at | true     |
      | 3  | AdultUsr   | 123456   | adult@catrobat.at  | 2000-01-15    | false    | not_required   |                    | true     |
      | 4  | Unverified | 123456   | unver@catrobat.at  | 2000-01-15    | false    | not_required   |                    | false    |

  Scenario: Parent info page is accessible
    Given I am on "/app/parent-info"
    And I wait for the page to be loaded
    Then the response should contain "Information for Parents"

  Scenario: Parent portal page is accessible
    Given I am on "/app/parent"
    And I wait for the page to be loaded
    Then the response should contain "Parent Portal"

  Scenario: Parent portal send link requires valid email
    Given I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "email": "",
        "captcha_token": ""
      }
    """
    And I request "POST" "/app/parent/send-link"
    Then the response status code should be "422"

  Scenario: Parent management page requires valid signed link
    Given I am on "/app/parent/manage?email=parent@catrobat.at"
    And I wait for the page to be loaded
    Then the response should contain "invalid or has expired"

  Scenario: Footer contains parent info link
    Given I am on homepage
    And I wait for the page to be loaded
    Then the response should contain "Parents"

  Scenario: Unverified user is redirected to verify-pending
    Given I log in as "Unverified" with the password "123456"
    And I am on "/app/"
    And I wait for the page to be loaded
    Then I should be on "/app/verify-pending"

  Scenario: Consent-pending user is redirected to consent-pending page
    Given I log in as "ChildTwo" with the password "123456"
    And I am on "/app/"
    And I wait for the page to be loaded
    Then I should be on "/app/consent-pending"
    And I should see "No extra email is sent. Just reload this page to continue."

  Scenario: Opening the parental consent link does not give consent
    When I open the parental consent link for "ChildTwo"
    And I wait for the page to be loaded
    Then I should see "Parental Consent Required"
    When I log in as "ChildTwo" with the password "123456"
    And I am on "/app/"
    And I wait for the page to be loaded
    Then I should be on "/app/consent-pending"

  Scenario: The button on the page of the parental consent link gives consent
    When I open the parental consent link for "ChildTwo"
    And I wait for the page to be loaded
    And I press "Give Parental Consent"
    And I wait for the page to be loaded
    Then I should see "Consent Granted"
    When I log in as "ChildTwo" with the password "123456"
    And I am on "/app/"
    And I wait for the page to be loaded
    Then I should be on "/app/"

  Scenario: The parental consent form is refused without the token of its page
    When I open the parental consent link for "ChildTwo"
    And I wait for the page to be loaded
    And I fill in the element ".login-container [name='_csrf_token']" with "wrong"
    And I press "Give Parental Consent"
    And I wait for the page to be loaded
    Then I should see "Invalid request. Please try again."
    And I should see "Parental Consent Required"
    And I should not see "Consent Granted"

  Scenario: A parent with a verified link can delete a child of the verified email
    When I open the parent management link for "parent@catrobat.at"
    And I wait for the page to be loaded
    Then I should see "ChildOne"
    When I accept the confirmation dialogs
    And I press "Delete Account"
    And I wait for the page to be loaded
    Then I should see "has been permanently deleted."

  Scenario: A parent cannot delete a child whose parent email changed after the link was opened
    When I open the parent management link for "parent@catrobat.at"
    And I wait for the page to be loaded
    Then I should see "ChildOne"
    Given the parent email of "ChildOne" is changed to "other@catrobat.at"
    And the parent email of "ChildTwo" is changed to "other@catrobat.at"
    When I accept the confirmation dialogs
    And I press "Delete Account"
    And I wait for the page to be loaded
    Then I should see "Your session has expired. Please request a new link."
    And I should not see "has been permanently deleted."
