@web @project_upload
Feature: Project upload page allows users to upload .catrobat files

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |

  Scenario: Not-logged-in user is redirected to login
    Given I am on "/app/project/upload"
    And I wait for the page to be loaded
    Then I should be on "/app/login"

  Scenario: Logged-in user sees the upload form with drop zone
    Given I log in as "Catrobat"
    And I am on "/app/project/upload"
    And I wait for the page to be loaded
    Then the element "#upload-drop-zone" should be visible
    And the element "#upload-file-input" should exist
    And the element "label#upload-drop-zone[for='upload-file-input']" should exist
    And the element "#upload-success-text[role='status']" should exist
    And the element "#upload-submit" should be visible

  Scenario: A logged-in user uploads a project through the page
    Given I log in as "Catrobat"
    And I am on "/app/project/upload"
    And I wait for the page to be loaded
    When I attach the project file "test.catrobat" to "upload-file-input"
    And I click "#upload-submit"
    Then I wait for the element "#upload-success" to be visible
    And I wait for the element "#upload-success-text" to contain "uploaded"

  Scenario: The reason for a rejected upload is in the language picked on the site
    Given I log in as "Catrobat"
    And I am on "/app/project/upload"
    And I wait for the page to be loaded
    And I switch the language to "Deutsch"
    And I wait for the page to be loaded
    When I attach the project file "invalid_archive.catrobat" to "upload-file-input"
    And I click "#upload-submit"
    Then I wait for the element "#upload-error-text" to contain "Ungültige Datei"

  Scenario: A file larger than the server's limit is refused before uploading
    Given I log in as "Catrobat"
    And I am on "/app/project/upload"
    And I wait for the page to be loaded
    Then the element ".project-upload" should have a attribute "data-max-file-size" with value "209715200"
    And I should see "Maximum file size is 200 MB."
    When I lower the upload size limit of the page to 100 bytes
    And I attach the project file "test.catrobat" to "upload-file-input"
    Then I wait for the element "#upload-error-text" to contain "File is too large"
    And the element "#upload-submit" should be disabled
