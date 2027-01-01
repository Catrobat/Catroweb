@web @studio
Feature: Every Studio should have an overview containing the most necessary information

  Background:
    And there are users:
      | id | name        |
      | 1  | StudioAdmin |
      | 2  | Catrobat    |
      | 3  | Catrobat1    |
    And there are projects:
      | id | name      | owned by |
      | 1  | program 1 | Catrobat |
    And there are studios:
      | id | name             | description     | allow_comments | is_public |
      | 1  | CatrobatStudio01 | hasADescription | true           | true      |
      | 2  | CatrobatStudio02 | hasADescription | true           | false      |
    And there are studio users:
      | id                                   | user        | studio_id | role   |
      | 00000000-0000-0000-0000-000000000001 | StudioAdmin | 1         | admin  |
      | 00000000-0000-0000-0000-000000000002 | Catrobat    | 1         | member |
      | 00000000-0000-0000-0000-000000000005 | StudioAdmin | 2         | admin  |
    And there are studio projects:
      | project   | user     | studio_id |
      | program 1 | Catrobat | 1         |
    And there are studio comments:
      | comment     | user     | studio_id |
      | Cool studio | Catrobat | 1         |
    And there are studio join requests:
      | User      | Studio              | Status   |
      | Catrobat1 | CatrobatStudio02   | declined |


  Scenario: Link previews escape the description exactly once
    Given there are studios:
      | id | name             | description           | allow_comments | is_public |
      | 3  | CatrobatStudio03 | Tom & "Jerry" < three | true           | true      |
    When I GET "/app/studio/3"
    Then the response status code should be "200"
    And the client response should contain "Tom &amp; &quot;Jerry&quot; &lt; three"
    And the client response should not contain "Tom&amp;#x20;"
    And the client response should not contain "&amp;quot"
    And the client response should not contain "Tom & "
    And the client response should not contain "< three"

  Scenario: Besides the overview every studio has a project and a comments tab
    Given I log in as "StudioAdmin"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I should see "CatrobatStudio01"
    And I should see "hasADescription"
    And I should see "public"
    And the ".member_count" element should contain "2"
    And the ".activity_count" element should contain "4"
    Then the "md-tabs" element should contain "projects"
    And the "md-tabs" element should contain "comments"
    And the element "#projects-pane" should be visible
    And the element "#comments-pane" should not be visible
    When I click "#comments-tab"
    Then the element "#projects-pane" should not be visible
    And the element "#comments-pane" should be visible
    When I click "#projects-tab"
    Then the element "#comments-pane" should not be visible
    And the element "#projects-pane" should be visible


  Scenario:  User not logged in and clicks join button should result to redirect to the login page
    Given I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And  the element ".studio-detail__header__details__join-button" should be visible
    When I click ".studio-detail__header__details__join-button"
    And I wait for the page to be loaded
    Then I should see "Login"

  Scenario:  User logged in and clicks join button of a public studio should result in joining the studio
    Given I log in as "Catrobat1"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And  the element ".studio-detail__header__details__join-button" should be visible
    When I click ".studio-detail__header__details__join-button"
    And  I wait for AJAX to finish
    And I wait for the page to be loaded
    Then the ".member_count" element should contain "3"
    And the element ".studio-detail__header__details__leave-button" should be visible

  Scenario:  User logged in and is member of the studio clicks leave button
    Given I log in as "Catrobat"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And  the element ".studio-detail__header__details__leave-button" should be visible
    When I click ".studio-detail__header__details__leave-button"
    And  I wait for AJAX to finish
    And I wait for the page to be loaded
    Then the ".member_count" element should contain "1"
    And the element ".studio-detail__header__details__join-button" should be visible

  Scenario: Anonymous user is redirected to login for invite-only studio
    Given I am on "/app/studio/2"
    And I wait for the page to be loaded
    Then I should see "Login"

  Scenario: User logged in and their request was declined form the admin of the private studio
    Given I log in as "Catrobat1"
    And I am on "/app/studio/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And  the element ".studio-detail__header__details__declined-button" should be visible

  Scenario: A leftover join request does not block joining a public studio
    Given there are studio join requests:
      | User      | Studio           | Status  |
      | Catrobat1 | CatrobatStudio01 | pending |
    And I log in as "Catrobat1"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".studio-detail__header__details__join-button" should be visible
    And the element ".studio-detail__header__details__pending-button" should not exist

  Scenario: User is logged in and tries to join the the private studio
    Given I log in as "Catrobat"
    And I am on "/app/studio/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And  the element ".studio-detail__header__details__join-button" should be visible
    When I click ".studio-detail__header__details__join-button"
    And  I wait for AJAX to finish
    And I wait for the page to be loaded
    Then the ".member_count" element should contain "1"
    And  the element ".studio-detail__header__details__pending-button" should be visible




