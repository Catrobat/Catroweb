@web @project_page
Feature: As a visitor on a computer I want to open a project on my phone

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name                | owned by | debug | has_missing_files |
      | 1  | public project      | Catrobat | false | false             |
      | 2  | hidden project      | Catrobat | false | false             |
      | 3  | debug build project | Catrobat | true  | false             |
      | 4  | lost files project  | Catrobat | false | true              |
    And the project "hidden project" is auto-hidden

  Scenario: The button opens a dialog with the QR code of the project
    Given I use a 1280 x 900 viewport
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for the element "#project-qr-code-button" to be visible
    And the element "#project-qr-code-modal" should not be visible
    When I click "#project-qr-code-button"
    Then I wait for the element "#project-qr-code" to be visible
    And the element "#project-qr-code" should have a attribute "src" with value "/app/project/1/qr-code"
    And the element "#project-qr-code-modal" should contain "Scan this QR code with your phone's camera"

  Scenario: On a phone there is no button
    Given I use a 412 x 823 viewport
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for the element "#projectDownloadButton-small" to be visible
    Then the element "#project-qr-code-button" should not be visible

  Scenario: A hidden project has no button, as it would not open on a phone without a login
    Given I use a 1280 x 900 viewport
    And I log in as "Catrobat"
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for the element "#projectDownloadButton" to be visible
    Then the element "#project-qr-code-button" should not exist
    And the element "#project-qr-code-modal" should not exist

  Scenario Outline: The owner gets no button for a project that nobody else can open
    Given I use a 1280 x 900 viewport
    And I log in as "Catrobat"
    And I am on "/app/project/<id>"
    And I wait for the page to be loaded
    And I wait for the element "#projectDownloadButton" to be visible
    Then the element "#project-qr-code-button" should not exist
    And the element "#project-qr-code-modal" should not exist

    Examples:
      | id |
      | 3  |
      | 4  |
