# OpenAPI Generation

## What is OpenAPI?

OpenAPI (formerly known as Swagger) is a specification for building APIs. It allows you to define your API's structure in a machine-readable format. With OpenAPI, you can generate client libraries, server stubs, documentation, and more. The OpenAPI specification is widely used for describing RESTful APIs.

## Why We Use OpenAPI

We use OpenAPI for the following reasons:

- **Standardization:** OpenAPI provides a standardized way to describe and document APIs, making it easier to communicate the structure of the API to both developers and consumers.
- **Code Generation:** OpenAPI allows for the automatic generation of client libraries and server code based on the API specification, reducing manual work and improving consistency.
- **Documentation:** With OpenAPI, we can automatically generate API documentation, which makes it easier for other developers to interact with and understand our API.
- **Validation:** OpenAPI enables the validation of incoming requests and outgoing responses based on the defined API schema, improving the reliability and robustness of the API.

## How to Run the OpenAPI Generation

To generate the OpenAPI code (e.g., client libraries, server stubs, etc.), you need to use the OpenAPI generator. This process is handled by the `yarn run generate-api` script.

### Prerequisites

- **Node.js and Corepack (Yarn)**: You need to have Node.js with Corepack enabled to run the generator.
- **OpenAPI Generator**: We use the OpenAPI Generator to generate API code and documentation. It's a popular tool that works with the OpenAPI specification.

### Steps to Run OpenAPI Generation

1. **Install Dependencies**

   Make sure you have all the required dependencies installed. If you haven't installed them already, run the following command to install the necessary yarn packages:

   ```bash
   yarn install
   composer install
   ```

2. **Run the OpenAPI Generation Command**

   To generate the API server, simply run the following command. Old files will be overwritten with the new ones

   ```bash
   yarn run generate-api
   bin/rector process src/Api/OpenAPI/Server/
   bin/php-cs-fixer fix src/Api/OpenAPI/Server/ --using-cache=no
   ```

   On an unchanged spec this must produce no diff. Never hand-edit `src/Api/OpenAPI/Server/`; change the spec or the pipeline instead:
   - Exception: `code-generation.sh` keeps `Service/`, `DependencyInjection/`, `OpenAPIServerBundle.php` and `Controller/Controller.php` (the base class of all controllers) as they are, so changes to those are made by hand.
   - Route requirements come from the path parameter's `pattern` (without one the generator emits `[a-z0-9]+`, which rejects UUIDs).
   - `sort-routes.php` puts literal routes before placeholder routes within each tag section (`/projects/search` before `/projects/{id}`), since the generator orders routes by operationId.
   - The generator writes model constraints (`@Assert\...`) and JMS metadata (`@Type`, `@SerializedName`) as docblock annotations, which neither Symfony's validator nor JMS reads. `rector-attributes.php` (run by `code-generation.sh`) turns them into PHP attributes on the request models (`*Request.php`; response models keep the annotations, since some handlers fill them with plain arrays a typed JMS attribute would refuse), so the request-body constraints the generator emits (`required`, `minLength`/`maxLength`, `minItems`/`maxItems`, `minimum`/`maximum`, `enum`, `pattern`) are enforced; `format` (email, uuid) is not: a body that breaks one gets a 422 `ErrorResponse` (`validation_error`, one detail per violation) before the handler runs. Changing one changes what the API accepts: check what the website and the Catroid app send first.

### Breaking Changes in the OpenAPI Spec

- **Deprecation Process:** The OpenAPI specification should **not** be changed in a way that breaks backwards compatibility without a thorough deprecation process. Any breaking changes should be communicated and coordinated with the app teams well in advance. This ensures a smooth transition and avoids breaking existing client applications that depend on the API.

  A proper deprecation process typically involves:
  - Marking the feature or endpoint as deprecated for a period of time.
  - Updating the documentation and communicating the changes to relevant teams.
  - Providing a clear timeline for the removal of deprecated features.
