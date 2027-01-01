import { app } from '../bootstrap'
import VerifyPendingController from '../controllers/security/verify-pending_controller'

app.register('security--verify-pending', VerifyPendingController)
