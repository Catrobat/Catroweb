@web @security
Feature:
  As a user, I want to be able to register

  Scenario: Register via the web should work
    Given I am on homepage
    And I wait for the page to be loaded
    And I open the menu
    Then I should see an "#btn-login" element
    When I click "#btn-login"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    When I follow "Create account"
    And I wait for the page to be loaded
    Then I should be on "/app/register"
    And I fill in "username__input" with "CatrobatNew"
    And I fill in "email__input" with "CatrobatNew@gmail.com"
    And I fill in "password__input" with "123456"
    And I fill in "date-of-birth__input" with "2000-01-15"
    Then I click "#register-btn"
    And I wait for AJAX to finish
    And I wait 2000 milliseconds
    Then I should be on "/app/verify-pending"

  Scenario: The date of birth field should use a native date input
    Given I am on "/app/register"
    And I wait for the page to be loaded
    Then the element "#date-of-birth" should have type "date"

  Scenario: Trying to register with a too short password should fail
    Given I am on "/app/register"
    And I wait for the page to be loaded
    And I fill in "username__input" with "CatrobatNew"
    And I fill in "email__input" with "CatrobatNew@gmail.com"
    And I fill in "password__input" with "12345"
    And I fill in "date-of-birth__input" with "2000-01-15"
    Then I click "#register-btn"
    And I wait for AJAX to finish
    Then I should be on "/app/register"
    And I should see "Password too short"

  Scenario: Trying to register with an existing username should fail
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    When I am on "/app/register"
    And I wait for the page to be loaded
    Then I should be on "/app/register"
    And I fill in "username__input" with "Catrobat"
    And I fill in "email__input" with "Catrobat@gmail.com"
    And I fill in "password__input" with "123456"
    And I fill in "date-of-birth__input" with "2000-01-15"
    Then I click "#register-btn"
    And I wait for AJAX to finish
    Then I should be on "/app/register"
    And I should see "Username already in use"

  Scenario: Trying to register with an existing e-mail-address should fail
    Given there are users:
      | id | name     | email               |
      | 1  | Catrobat | dev1@pocketcode.org |
    When I am on "/app/register"
    And I wait for the page to be loaded
    Then I should be on "/app/register"
    And I fill in "username__input" with "CatrobatNew"
    And I fill in "email__input" with "dev1@pocketcode.org"
    And I fill in "password__input" with "123456"
    And I fill in "date-of-birth__input" with "2000-01-15"
    Then I click "#register-btn"
    And I wait for AJAX to finish
    Then I should be on "/app/register"
    And I should see "Email already in use"

  Scenario: Trying to register with an e-mail address as username should fail
    Given I am on "/app/register"
    And I wait for the page to be loaded
    And I fill in "username__input" with "catro@bat.org"
    And I fill in "email__input" with "dev1337@pocketcode.org"
    And I fill in "password__input" with "123456"
    And I fill in "date-of-birth__input" with "2000-01-15"
    Then I click "#register-btn"
    And I wait for AJAX to finish
    Then I should be on "/app/register"
    And I should see "Username must not contain an email address"

  Scenario: Registering should automatically log me in and show verify-pending
    Given I am on "/app/register"
    And I wait for the page to be loaded
    And I fill in "username__input" with "CatrobatNew"
    And I fill in "email__input" with "CatrobatNew@gmail.com"
    And I fill in "password__input" with "123456"
    And I fill in "date-of-birth__input" with "2000-01-15"
    Then I click "#register-btn"
    And I wait for AJAX to finish
    And I wait 2000 milliseconds
    Then I should be on "/app/verify-pending"

  Scenario: The password should be hidden as default behaviour
    Given I am on "/app/register"
    And I wait for the page to be loaded
    And I fill in "password__input" with "123456"
    Then the element "#password" should have type "password"
    And the element "#password" should not have type "text"

  Scenario: The visibility of the password should be changeable via a button
    Given I am on "/app/register"
    And I wait for the page to be loaded
    When I click ".password-toggle"
    Then the element "#password" should have type "text"
    And the element "#password" should not have type "password"
    When I click ".password-toggle"
    Then the element "#password" should have type "password"
    And the element "#password" should not have type "text"

  Scenario: Register button text should have correct HTML markup with separate id and class
    Given I am on "/app/register"
    And I wait for the page to be loaded
    Then I should see an "#register-btn__text" element
    And the element "#register-btn__text" should not have attribute "id" with value "register-btn__text ms-2"
