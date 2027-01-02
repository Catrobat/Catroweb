@web @project_page
Feature: The code view of a remix shows what was changed compared with its original

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | Remixer  |
    And there are projects:
      | id | name     | owned by | remix_root | private |
      | 1  | Sky Race | Catrobat | true       | false   |
      | 2  | My Race  | Remixer  | false      | false   |
      | 3  | Secret   | Catrobat | true       | true    |
      | 4  | Spin-off | Remixer  | false      | false   |
    And there are forward remix relations:
      | ancestor_id | descendant_id | depth |
      | 1           | 1             | 0     |
      | 1           | 2             | 1     |
      | 2           | 2             | 0     |
      | 3           | 3             | 0     |
      | 3           | 4             | 1     |
      | 4           | 4             | 0     |
    And project "1" has extracted code xml:
      """
      <program><object name="Background"/>
      <object name="Cat"><script type="StartScript">
        <brick type="ShowBrick"/>
        <brick type="NoteBrick" text="old note"/>
        <brick type="HideBrick"/>
      </script></object>
      <object name="Tree"/></program>
      """
    And project "2" has extracted code xml:
      """
      <program><object name="Background"/>
      <object name="Cat"><look name="Hat"/><script type="StartScript">
        <brick type="ShowBrick"/>
        <brick type="NoteBrick" text="new note"/>
        <brick type="WaitBrick"/>
      </script></object>
      <object name="Dog"/></program>
      """

  Scenario: Comparing marks what is new, changed and removed, and can be switched off again
    Given I am on "/app/project/2"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "Compare with Sky Race"
    Then the element ".cv-change-badge" should not exist
    When I click "[data-code-compare]"
    Then I wait for the element "[data-code-comparison-status]" to contain "Compared with the current version of Sky Race"
    And the element "[data-code-comparison-status]" should contain "Objects – New: 1 · Changed: 1 · Removed: 1"
    And the element "[data-code-compare][aria-pressed='true']" should exist
    And the element ".cv-block.cv-change--changed" should contain "new note"
    And the element ".cv-block.cv-change--changed .cv-change-before" should contain "old note"
    And the element ".cv-block.cv-change--added" should contain "Wait"
    And the element ".cv-block.cv-change--removed" should contain "Hide"
    And the element ".cv-sprite__header > .cv-change--added" should contain "New"
    And the element ".cv-sprite__header > .cv-change--removed" should contain "Removed"
    And the element ".cv-tab .cv-change--changed" should contain "Changed"
    When I click "[data-code-compare]"
    Then the element ".cv-change-badge" should not exist
    And the element "[data-code-compare][aria-pressed='false']" should exist

  Scenario: A remix with the same code says so
    Given project "2" has extracted code xml:
      """
      <program><object name="Background"/>
      <object name="Cat"><script type="StartScript">
        <brick type="ShowBrick"/>
        <brick type="NoteBrick" text="old note"/>
        <brick type="HideBrick"/>
      </script></object>
      <object name="Tree"/></program>
      """
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "Compare with Sky Race"
    And I activate the button "[data-code-compare]"
    Then I wait for the element "[data-code-comparison-status]" to contain "The scripts, looks and sounds are the same."
    And the element ".cv-change-badge" should not exist

  @code_view_translation
  Scenario: Translated code stays translated when comparing is switched on and off
    Given project "2" has extracted code xml:
      """
      <program><object name="Cat"><script type="StartScript">
        <brick type="SpeakBrick" text="Este es el texto del gato."/>
      </script></object></program>
      """
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "Este es el texto del gato."
    And I activate the button "[data-code-translate]"
    And I wait for the element "[data-code-translation-status]" to contain "Machine translated into"
    And I select "fr" from "code-view-target-language"
    And I activate the button "[data-code-translate]"
    And I wait for the element "#code-view-panel" to contain "translated Este es el texto del gato."
    And I click "[data-code-compare]"
    Then I wait for the element "[data-code-comparison-status]" to contain "Compared with the current version of Sky Race"
    And the element ".cv-block.cv-change--added" should contain "translated Este es el texto del gato."
    And the element "[data-code-translation-status]" should contain "Machine translated into French"
    And the element "[data-code-original]" should be visible
    When I click "[data-code-compare]"
    Then the element ".cv-change-badge" should not exist
    And the element ".cv-sprite .cv-block" should contain "translated Este es el texto del gato."
    When I activate the button "[data-code-original]"
    Then I should not see "translated Este es el texto del gato."

  Scenario: The code stays when the original's code can't be loaded
    Given project "1" has no extracted files
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "Compare with Sky Race"
    And I activate the button "[data-code-compare]"
    Then I wait for the element "[data-code-comparison-status]" to contain "Could not load the original to compare."
    And the element "#code-view-panel" should contain "Dog"

  Scenario: A project that is not a remix has nothing to compare with
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    Then the element "#code-view-toggle" should exist
    And the element "[data-code-comparison-template]" should not exist

  Scenario: A private original is not given away
    Given I am on "/app/project/4"
    And I wait for the page to be loaded
    Then the element "#code-view-toggle" should exist
    And the element "[data-code-comparison-template]" should not exist
    And the response should not contain "Secret"
