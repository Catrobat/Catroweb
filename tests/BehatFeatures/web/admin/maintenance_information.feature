@admin
Feature: Maintenance information

  Background:
    Given there are admins:
      | name  | password | email                | id |
      | Admin | 123456   | admin@pocketcode.org | 1  |

    And there are maintenance information:
      | Id | Maintenance Start      | Maintenance End  | Additional Information | Icon  | Active | Title |
      | 1  | 2020-02-03             | 2020-05-04       |        test            | error | true   | test  |
      | 2  | 2020-02-03             | 2020-05-04       |        test2           | error | false  | test2 |
      | 3  | 2020-02-03             | 2020-05-04       |                        | error | false  | test3 |

  Scenario: List all maintenance information:
    Given I log in as "Admin" with the password "123456"
    And I am on "/admin/user-communication/maintenance-info/list"
    And I wait for the page to be loaded
    Then I should see the ready maintenance information table:
      | Feature Name | Active | Maintenance Start | Maintenance End | Additional Information | Icon  | Actions |
      | test         | yes    | February 3, 2020  | May 4, 2020     |        test            | error | Edit    |
      | test2        | no     | February 3, 2020  | May 4, 2020     |        test2           | error | Edit    |
      | test3        | no     | February 3, 2020  | May 4, 2020     |                        | error | Edit    |

  Scenario: There should be maintenance information
    Given I am on "/app/"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#viewID_1" to be visible
    And I should see "test"
    And I should not see "test2"
    When I click ".expand-button"
    Then I should see "Additional information: test"


  Scenario: There should be no maintenance information if closed
    Given I am on "/app/"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#viewID_1" to be visible
    When I click ".close-button"
    Then the element "#viewID_1" should not be visible



  Scenario: An active maintenance banner with id above 3 shows its name and dates
    Given there are maintenance information:
      | Id | Maintenance Start | Maintenance End | Additional Information | Icon  | Active | Title    |
      | 4  | 2020-02-03        | 2020-05-04      |                        | error | true   | Feature4 |
    When I am on "/app/"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#viewID_4" to be visible
    And I should see "Feature4"
    And I should see "2020-02-03"
    And I should see "2020-05-04"

  Scenario: An active maintenance banner without dates shows its name
    Given there are maintenance information:
      | Id | Maintenance Start | Maintenance End | Additional Information | Icon  | Active | Title          |
      | 4  |                   |                 |                        | info  | true   | FeatureNoDates |
    When I am on "/app/"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#viewID_4" to be visible
    And I should see "FeatureNoDates"
