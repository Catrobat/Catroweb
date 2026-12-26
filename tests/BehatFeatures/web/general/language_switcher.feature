@web @translations
Feature: Users can choose between multiple languages. Text should be automatically translated.

  Background:
    Given there are users:
      | id | name      |
      | 1  | Catrobat  |
      | 2  | OtherUser |
    And there are projects:
      | id | name    | owned by  |
      | 1  | Minions | Catrobat  |
      | 2  | Galaxy  | OtherUser |
      | 3  | Alone   | Catrobat  |
    And there are project reactions:
      | user      | project | type | created at       |
      | Catrobat  | 1       | 1    | 01.01.2017 12:00 |
      | Catrobat  | 2       | 2    | 01.01.2017 12:00 |
      | OtherUser | 1       | 4    | 01.01.2017 12:00 |


  Scenario Outline: The document and alternate link preserve the selected language tag
    Given I am on homepage
    And I set the cookie "hl" to "<locale>"
    When I am on homepage
    And I wait for the page to be loaded
    Then I should see an "html[lang='<tag>']" element
    And I should see a "link[rel='alternate'][hreflang='<tag>']" element

    Examples:
      | locale  | tag     |
      | pt_BR   | pt-BR   |
      | zh_CN   | zh-CN   |
      | zh_TW   | zh-TW   |
      | sr_Latn | sr-Latn |
      | chr_US  | chr-US  |
      | kab_KAB | kab     |

  Scenario: user can choose their language from a dropdown menu in the footer
    Given I am on homepage
    Then the selected language should be "English"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then one of the ".project-list__title" elements should contain "Trending projects"
    But I should not see "Interessante Projekte"
    Then I switch the language to "Deutsch"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the selected language should be "Deutsch"
    And I wait for the element "#home-projects" to be visible
    And one of the ".project-list__title" elements should contain "Interessante Projekte"
    But I should not see "Trending projects"

  Scenario: Users should be able to switch the language
    Given the selected language is "English"
    And I am on the homepage
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then one of the ".project-list__title" elements should contain "Popular projects"
    And the element "#home-projects__popular" should be visible
    When I switch the language to "Russisch"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then one of the ".project-list__title" elements should contain "Популярные проекты"
    And the element "#home-projects__popular" should be visible
    When I switch the language to "French"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then one of the ".project-list__title" elements should contain "Projets populaires"
    And the element "#home-projects__popular" should be visible
    When I switch the language to "Deutsch"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then one of the ".project-list__title" elements should contain "Beliebte Projekte"
    And the element "#home-projects__popular" should be visible

  Scenario: Right-to-left languages are laid out from right to left
    Given I am on the homepage
    And I wait for the page to be loaded
    Then the element "html" should have a attribute "dir" with value "ltr"
    When I switch the language to "Arabic"
    And I wait for the page to be loaded
    Then the element "html" should have a attribute "dir" with value "rtl"
    And the element "html" should have a attribute "lang" with value "ar"
    And the page should not scroll horizontally
    When I switch the language to "English"
    And I wait for the page to be loaded
    Then the element "html" should have a attribute "dir" with value "ltr"

  Scenario: User with selected russian language see details on program page
    Given there are forward remix relations:
      | ancestor_id | descendant_id | depth |
      | 1           | 1             | 0     |
      | 1           | 2             | 1     |
      | 2           | 2             | 0     |
      | 3           | 3             | 0     |
    And I am on "/app/project/1"
    And the selected language is "English"
    And I wait for the page to be loaded
    Then I should see "Download"
    When I switch the language to "Russisch"
    And I wait for the page to be loaded
    Then I should see "Скачать"
