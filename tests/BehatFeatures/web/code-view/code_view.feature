@web @project_page
Feature: As a visitor I want to see inline code view on the project page

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name    | owned by |
      | 1  | Project | Catrobat |

  Scenario: Project page shows the code view toggle button
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    Then the element "#code-view-inline" should exist
    And the element "#code-view-toggle" should be visible

  Scenario: Code view panel is hidden by default
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    Then the element "#code-view-panel" should not be visible

  @code_view_translation
  Scenario: Translating and restoring the code keeps the sprite expanded
    Given project "1" has extracted code xml:
      """
      <program><object name="Cat"><look name="Costume"/><script type="StartScript">
        <brick type="NoteBrick" text="Hola, ¿quieres jugar?"/>
      </script></object>
      <object name="Dog"><script type="StartScript">
        <brick type="SpeakBrick" text="Este es el texto del perro."/>
      </script></object></program>
      """
    And I am on "/api/projects/1/code"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "Hola, ¿quieres jugar?"
    And I click ".cv-sprite:first-child [data-tab='looks']"
    And I click ".cv-sprite:nth-of-type(2) .cv-sprite__header"
    And I activate the button "[data-code-translate]"
    And I wait for the element "[data-code-translation-status]" to contain "Machine translated into"
    When I select "fr" from "code-view-target-language"
    Then I wait for the element "[data-code-translate]" to contain "Translate to French"
    And I wait for the element "[data-code-translation-status]" to contain "Still showing"
    When I activate the button "[data-code-translate]"
    Then I wait for the element "#code-view-panel" to contain "translated Este es el texto del perro."
    And the element ".cv-sprite:nth-of-type(2) .cv-sprite__body" should be visible
    And the element ".cv-sprite:first-child [data-tab-panel='looks']" should be visible
    When I activate the button "[data-code-original]"
    Then I should not see "translated Este es el texto del perro."
    And I wait for the element "#code-view-panel" to contain "Este es el texto del perro."
    And the element ".cv-sprite:nth-of-type(2) .cv-sprite__body" should be visible
    And the element ".cv-sprite:first-child [data-tab-panel='looks']" should be visible

  @code_view_translation
  Scenario: Visitors can choose the source for a project with only variable names
    Given I use a 1280 x 800 viewport
    And project "1" has extracted code xml:
      """
      <program><object name="Cat"><script type="StartScript">
        <brick type="SetVariableBrick" variable="puntos"/>
      </script></object></program>
      """
    And I am on "/api/projects/1/code"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "puntos"
    And I activate the button "[data-code-translate]"
    Then I wait for the element "[data-code-translation-status]" to contain "Choose the source language"
    When I select "fr" from "code-view-source-language"
    And I activate the button "[data-code-translate]"
    Then I wait for the element "#code-view-panel" to contain "translated puntos"
    And the element ".cv-field--choice .cv-translation-name" should be visible
    And the element ".cv-field:not(.cv-field--choice) .cv-translation-name" should be visible
    When I click ".cv-field--choice .cv-translation-name"
    Then I wait for the element ".tooltip .tooltip-inner" to contain "puntos"
    And the element "#sidebar:not(.inactive)" should be visible
    When I press escape in the element ".cv-field--choice .cv-translation-name"
    Then the element ".tooltip.show" should not exist
    And the element "#sidebar:not(.inactive)" should be visible
    When I press escape in the element ".cv-field--choice .cv-translation-name"
    Then the element "#sidebar.inactive" should exist
    When I activate the button "[data-code-original]"
    Then I should not see "translated puntos"

  @code_view_translation
  Scenario: A stale translation request reloads the code view
    Given project "1" has extracted code xml:
      """
      <program><object name="Cat"><script type="StartScript">
        <brick type="NoteBrick" text="The original note."/>
      </script></object></program>
      """
    And I am on "/api/projects/1/code"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "The original note."
    Given project "1" has extracted code xml:
      """
      <program><object name="Cat"><script type="StartScript">
        <brick type="NoteBrick" text="The updated note."/>
      </script></object></program>
      """
    When I activate the button "[data-code-translate]"
    Then I wait for the element "#code-view-panel" to contain "The updated note."
    And I should not see "The original note."

  Scenario: Clicking toggle shows the code view panel
    Given project "1" has extracted code xml:
      """
      <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
      <program>
        <header>
          <programName>TestProject</programName>
          <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
        </header>
        <objectList>
          <object name="Background">
            <lookList/>
            <soundList/>
            <scriptList>
              <script type="StartScript">
                <brickList>
                  <brick type="WaitBrick">
                    <formulaList>
                      <formula category="TIME_TO_WAIT_IN_SECONDS">
                        <type>NUMBER</type>
                        <value>1</value>
                      </formula>
                    </formulaList>
                  </brick>
                </brickList>
              </script>
            </scriptList>
          </object>
        </objectList>
      </program>
      """
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I activate the button "#code-view-toggle"
    And I wait for AJAX to finish
    Then I wait for the element "#code-view-panel" to contain "Background"

  Scenario: Code view shows sprite names and scripts
    Given project "1" has extracted code xml:
      """
      <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
      <program>
        <header>
          <programName>TestProject</programName>
          <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
        </header>
        <objectList>
          <object name="Background">
            <lookList/>
            <soundList/>
            <scriptList/>
          </object>
          <object name="Cat">
            <lookList/>
            <soundList/>
            <scriptList>
              <script type="StartScript">
                <brickList>
                  <brick type="ShowBrick"/>
                  <brick type="HideBrick"/>
                </brickList>
              </script>
            </scriptList>
          </object>
        </objectList>
      </program>
      """
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I activate the button "#code-view-toggle"
    And I wait for AJAX to finish
    Then I wait for the element "#code-view-panel" to contain "Background"
    And I should see "Cat"

  Scenario: Clicking toggle again hides the code view panel
    Given project "1" has extracted code xml:
      """
      <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
      <program>
        <header>
          <programName>TestProject</programName>
          <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
        </header>
        <objectList>
          <object name="Background">
            <lookList/>
            <soundList/>
            <scriptList/>
          </object>
        </objectList>
      </program>
      """
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I activate the button "#code-view-toggle"
    And I wait for AJAX to finish
    Then I wait for the element "#code-view-panel" to contain "Background"
    When I activate the button "#code-view-toggle"
    Then the element "#code-view-panel" should not be visible

  Scenario: Code view shows the bricks as the app does, made by the code export
    Given project "1" has extracted code xml:
      """
      <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
      <program>
        <header>
          <programName>TestProject</programName>
          <catrobatLanguageVersion>0.99</catrobatLanguageVersion>
        </header>
        <objectList>
          <object name="Background">
            <lookList/>
            <soundList/>
            <scriptList>
              <script type="StartScript">
                <brickList>
                  <brick type="WaitBrick"/>
                </brickList>
              </script>
            </scriptList>
          </object>
        </objectList>
      </program>
      """
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I activate the button "#code-view-toggle"
    And I wait for AJAX to finish
    Then I wait for the element "#code-view-panel" to contain "When scene starts"
    And the element ".cv-field" should exist
    And I should see "Wait"
    And I should see "second"

  @code_view_translation
  Scenario: Code view shows global, multiplayer and local variable and list declarations
    Given project "1" has extracted code xml:
      """
      <program>
        <symbol kind="variable" scope="project" name="score"/>
        <symbol kind="variable" scope="multiplayer" name="turn"/>
        <symbol kind="list" scope="project" name="items"/>
        <object name="Cat">
          <symbol kind="variable" scope="local" name="hp"/>
          <symbol kind="list" scope="local" name="bag"/>
          <script type="StartScript">
            <brick type="SetVariableBrick" variable="score"/>
          </script>
        </object>
      </program>
      """
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element "#code-view-panel" to contain "Variables for all actors and objects"
    Then the element ".cv-declarations--project" should contain "Variables for connected devices"
    And the element ".cv-declarations--project" should contain "Lists for all actors and objects"
    And the element ".cv-declarations--project" should contain "score"
    And the element ".cv-declarations--project" should contain "turn"
    And the element ".cv-declarations--project" should contain "items"
    And the element ".cv-declarations--local" should contain "Variables for this actor or object only"
    And the element ".cv-declarations--local" should contain "Lists for this actor or object only"
    And the element ".cv-declarations--local" should contain "hp"
    And the element ".cv-declarations--local" should contain "bag"
    When I activate the button "[data-code-translate]"
    And I wait for the element "[data-code-translation-status]" to contain "Choose the source language"
    When I select "fr" from "code-view-source-language"
    And I activate the button "[data-code-translate]"
    Then I wait for the element ".cv-declarations--project" to contain "translated score"
    And the element ".cv-declarations--local" should contain "translated hp"

  Scenario: Code view says so when a project's code cannot be shown
    Given project "1" has extracted code xml:
      """
      <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
      <program>
        <!-- BROKEN: the test code export fails on this -->
        <objectList/>
      </program>
      """
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I activate the button "#code-view-toggle"
    And I wait for AJAX to finish
    Then I wait for the element "#code-view-panel" to contain "code can't be shown"
    And the element ".cv-retry-btn" should not exist

  Scenario: Code view says so when the project has no files
    Given project "1" has no extracted files
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I activate the button "#code-view-toggle"
    And I wait for AJAX to finish
    Then I wait for the element "#code-view-panel" to contain "code can't be shown"

  @code_view_translation
  Scenario: Long declarations start collapsed, cut off, filter and highlight where a variable is used
    Given project "1" has extracted code xml:
      """
      <program>
        <symbol kind="variable" scope="project" name="v01"/>
        <symbol kind="variable" scope="project" name="v02"/>
        <symbol kind="variable" scope="project" name="v03"/>
        <symbol kind="variable" scope="project" name="v04"/>
        <symbol kind="variable" scope="project" name="v05"/>
        <symbol kind="variable" scope="project" name="v06"/>
        <symbol kind="variable" scope="project" name="v07"/>
        <symbol kind="variable" scope="project" name="v08"/>
        <symbol kind="variable" scope="project" name="v09"/>
        <symbol kind="variable" scope="project" name="v10"/>
        <symbol kind="variable" scope="project" name="v11"/>
        <symbol kind="variable" scope="project" name="v12"/>
        <symbol kind="variable" scope="project" name="v13"/>
        <symbol kind="variable" scope="project" name="v14"/>
        <symbol kind="variable" scope="project" name="v15"/>
        <symbol kind="variable" scope="project" name="v16"/>
        <symbol kind="variable" scope="project" name="v17"/>
        <symbol kind="variable" scope="project" name="v18"/>
        <symbol kind="variable" scope="project" name="v19"/>
        <symbol kind="variable" scope="project" name="v20"/>
        <symbol kind="variable" scope="project" name="v21"/>
        <symbol kind="variable" scope="project" name="v22"/>
        <symbol kind="variable" scope="project" name="v23"/>
        <symbol kind="variable" scope="project" name="v24"/>
        <symbol kind="variable" scope="project" name="v25"/>
        <symbol kind="variable" scope="project" name="v26"/>
        <object name="Cat">
          <symbol kind="variable" scope="local" name="hp"/>
          <script type="StartScript">
            <brick type="SetVariableBrick" variable="v02"/>
            <brick type="SetVariableBrick" variable="hp"/>
          </script>
        </object>
      </program>
      """
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I click ".cookie-consent-decline"
    When I activate the button "#code-view-toggle"
    And I wait for the element ".cv-declarations--project .cv-sprite__header" to contain "Variables: 26 · Lists: 0"
    Then the element ".cv-decl-body" should not be visible
    When I activate the button ".cv-declarations--project .cv-sprite__header"
    Then the element ".cv-decl-body" should be visible
    And the element ".cv-decl-group__title" should contain "(26)"
    And the element ".cv-decl-more" should contain "+2 more"
    And the element "[data-cv-decl-key='name-25']" should not be visible
    When I activate the button ".cv-decl-more"
    Then the element "[data-cv-decl-key='name-25']" should be visible
    And the element "[data-cv-decl-key='name-24']" should have focus
    When I enter "v26" into visible ".cv-decl-filter"
    Then the element "[data-cv-decl-key='name-0']" should not be visible
    And the element "[data-cv-decl-key='name-25']" should be visible
    When I activate the button "[data-cv-decl-key='name-1']"
    Then I wait for the element ".cv-uses" to contain "Bricks using v02: 1"
    And the element ".cv-block .cv-use" should contain "v02"
    And the element ".cv-declarations--local" should contain "hp"
